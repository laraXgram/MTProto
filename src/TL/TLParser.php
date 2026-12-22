<?php

declare(strict_types=1);

namespace LaraGram\MTProto\TL;

use LaraGram\MTProto\Exceptions\MTProtoException;

/**
 * TL Schema Parser
 * 
 * Parses TL schema files (.tl) into structured PHP objects
 * 
 * TL Schema Format:
 * - Comments: // single line or /* multi line
 * - Constructors: name#id param:Type = ResultType;
 * - Methods: name#id param:Type = ResultType; (after ---functions--- marker)
 * - Flags: param:flags.N?Type
 * - Vectors: Vector<Type>
 * - Bare types: %Type
 */
final class TLParser
{
    /** @var array<string, TLConstructor> Parsed constructors by name */
    private array $constructors = [];

    /** @var array<int, TLConstructor> Parsed constructors by ID */
    private array $constructorsById = [];

    /** @var array<string, TLMethod> Parsed methods by name */
    private array $methods = [];

    /** @var array<int, TLMethod> Parsed methods by ID */
    private array $methodsById = [];

    /** @var array<string, TLType> Types */
    private array $types = [];

    /** API layer the schema declares (`// LAYER N`), if any. */
    private ?int $layer = null;

    private \LaraGram\Filesystem\Filesystem $files;

    /**
     * How the constructors read so far are read, by constructor id: kept here
     * so every serializer of the schema shares them.
     *
     * @internal {@see TLSerializer::plan()}
     * @var array<int, array{0: string, 1: list<array{0: int, 1: string, 2: ?string, 3: int, 4: TLParameter}>}|null>
     */
    public array $readPlans = [];

    /** Process-wide parser shared by every client (the schema is read-only). */
    private static ?self $shared = null;

    public function __construct(?\LaraGram\Filesystem\Filesystem $files = null)
    {
        $this->files = $files ?? new \LaraGram\Filesystem\Filesystem();
    }

    /**
     * The process-wide schema: the compiled `Generated/schema.json` when present
     * (whatever the Generated classes were built from - package or published
     * schemas), otherwise the package `.tl` files parsed once.
     */
    public static function shared(): self
    {
        if (self::$shared !== null) {
            return self::$shared;
        }

        $parser = new self();
        $compiled = dirname(__DIR__) . '/Generated/' . Compiler\SchemaCompiler::RUNTIME_SCHEMA;
        $data = is_file($compiled) ? json_decode((string) file_get_contents($compiled), true) : null;

        if (is_array($data) && isset($data['constructors'], $data['methods'])) {
            $parser->loadCompiled($data);
        } else {
            foreach (SchemaSource::files(SchemaSource::packagePath()) as $path) {
                $parser->parseFile($path);
            }
        }

        return self::$shared = $parser;
    }

    /**
     * Forget the shared parser (after recompiling in the same process).
     */
    public static function flushShared(): void
    {
        self::$shared = null;
    }

    /**
     * The layer declared by the parsed schema, or null when it has no marker.
     */
    public function layer(): ?int
    {
        return $this->layer;
    }

    /**
     * Load a schema compiled by {@see \LaraGram\MTProto\TL\Compiler\SchemaCompiler}.
     *
     * @param array{layer?: int, constructors: list<array>, methods: list<array>} $data
     */
    public function loadCompiled(array $data): static
    {
        $this->readPlans = [];
        $build = static function (array $row, string $class): TLConstructor|TLMethod {
            [$id, $fullName, $type, $rawParams] = $row;

            $params = [];
            foreach ($rawParams as [$name, $pType, $optional, $flagIndex, $flagField, $vector, $bare]) {
                $params[] = new TLParameter($name, $pType, $optional, $flagIndex, $flagField, $vector, $bare);
            }

            $dot = strrpos($fullName, '.');

            return new $class(
                name: $dot === false ? $fullName : substr($fullName, $dot + 1),
                id: $id,
                type: $type,
                params: $params,
                namespace: $dot === false ? '' : substr($fullName, 0, $dot),
            );
        };

        foreach ($data['constructors'] as $row) {
            $constructor = $build($row, TLConstructor::class);
            $this->constructors[$constructor->getFullName()] = $constructor;
            $this->constructorsById[$constructor->getId()] = $constructor;
        }

        foreach ($data['methods'] as $row) {
            $method = $build($row, TLMethod::class);
            $this->methods[$method->getFullName()] = $method;
            $this->methodsById[$method->getId()] = $method;
        }

        if (isset($data['layer'])) {
            $this->layer = (int) $data['layer'];
        }

        $this->buildTypes();

        return $this;
    }

    /**
     * Parse a TL schema file
     */
    public function parseFile(string $filePath): void
    {
        if (!$this->files->exists($filePath)) {
            throw new MTProtoException("TL schema file not found: {$filePath}");
        }

        $this->parse($this->files->get($filePath));
    }

    /**
     * Parse TL schema content
     */
    public function parse(string $content): void
    {
        $this->readPlans = [];
        $this->layer = SchemaSource::layerFromContent($content) ?? $this->layer;

        // Remove multi-line comments
        $content = preg_replace('/\/\*.*?\*\//s', '', $content);

        // Split into lines
        $lines = explode("\n", $content);

        $inFunctions = false;

        foreach ($lines as $line) {
            $line = trim($line);

            // Skip empty lines and single-line comments
            if (empty($line) || str_starts_with($line, '//')) {
                continue;
            }

            // Check for section markers
            if ($line === '---functions---') {
                $inFunctions = true;
                continue;
            }

            if ($line === '---types---') {
                $inFunctions = false;
                continue;
            }

            // Skip layer declarations and other markers
            if (str_starts_with($line, '---') || !str_contains($line, '=')) {
                continue;
            }

            // Parse the definition
            $this->parseDefinition($line, $inFunctions);
        }

        // Build type mappings
        $this->buildTypes();
    }

    /**
     * Parse a single definition line
     */
    private function parseDefinition(string $line, bool $isFunction): void
    {
        // Remove trailing semicolon
        $line = rtrim($line, ';');

        // Remove generic type annotations like {X:Type}
        $line = preg_replace('/\{[^}]+\}/', '', $line);
        $line = trim($line);

        // Split into left and right parts (around '=')
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            return; // Invalid line
        }

        $leftPart = trim($parts[0]);
        $resultType = trim($parts[1]);

        // Parse left part: namespace.name#id params...
        if (!preg_match('/^([a-zA-Z0-9_.]+)(?:#([0-9a-f]+))?\s*(.*)?$/i', $leftPart, $matches)) {
            return;
        }

        $fullName = $matches[1];
        $hexId = $matches[2] ?? '';
        $paramsStr = $matches[3] ?? '';

        // Extract namespace and name
        $namespace = '';
        $name = $fullName;
        if (str_contains($fullName, '.')) {
            $nameParts = explode('.', $fullName);
            $name = array_pop($nameParts);
            $namespace = implode('.', $nameParts);
        }

        // Calculate or parse ID
        $id = $hexId ? hexdec($hexId) : $this->calculateCRC32($line);

        // Parse parameters
        $params = $this->parseParameters($paramsStr);

        if ($isFunction) {
            $method = new TLMethod(
                name: $name,
                id: (int) $id,
                type: $resultType,
                params: $params,
                namespace: $namespace,
            );
            $this->methods[$method->getFullName()] = $method;
            $this->methodsById[(int) $id] = $method;
        } else {
            $constructor = new TLConstructor(
                name: $name,
                id: (int) $id,
                type: $resultType,
                params: $params,
                namespace: $namespace,
            );
            $this->constructors[$constructor->getFullName()] = $constructor;
            $this->constructorsById[(int) $id] = $constructor;
        }
    }

    /**
     * Parse parameter string into array of TLParameter objects
     */
    private function parseParameters(string $paramsStr): array
    {
        $params = [];
        $paramsStr = trim($paramsStr);

        if (empty($paramsStr)) {
            return $params;
        }

        // Split by whitespace
        $parts = preg_split('/\s+/', $paramsStr);

        foreach ($parts as $part) {
            $part = trim($part);
            if (empty($part) || !str_contains($part, ':')) {
                continue;
            }

            // Parse name:type
            [$name, $type] = explode(':', $part, 2);

            $isOptional = false;
            $flagIndex = null;
            $flagField = null;
            $isVector = false;
            $isBare = false;

            // Check for flag (e.g., flags.0?true)
            if (preg_match('/^([a-zA-Z_][a-zA-Z0-9_]*)\.(\d+)\?(.+)$/', $type, $flagMatch)) {
                $flagField = $flagMatch[1];
                $flagIndex = (int) $flagMatch[2];
                $type = $flagMatch[3];
                $isOptional = true;
            }

            // Check for bare type
            if (str_starts_with($type, '%')) {
                $isBare = true;
                $type = substr($type, 1);
            }

            // Check for boxed generic type (e.g., !X means boxed object)
            if (str_starts_with($type, '!')) {
                // Boxed is the default, so just remove the prefix
                $type = substr($type, 1);
            }

            // Check for vector (boxed Vector<T> or bare vector<T>)
            if (preg_match('/^[Vv]ector<%?(.+)>$/', $type, $vecMatch)) {
                $isVector = true;
                $type = $vecMatch[1];
                // Bare vector uses lowercase 'v'
                if (str_starts_with($type, '%')) {
                    $type = substr($type, 1);
                }
            }

            $params[] = new TLParameter(
                name: $name,
                type: $type,
                isOptional: $isOptional,
                flagIndex: $flagIndex,
                flagField: $flagField,
                isVector: $isVector,
                isBare: $isBare,
            );
        }

        return $params;
    }

    /**
     * Build type mappings from constructors
     */
    private function buildTypes(): void
    {
        $typeConstructors = [];

        foreach ($this->constructors as $constructor) {
            $typeName = $constructor->getType();
            if (!isset($typeConstructors[$typeName])) {
                $typeConstructors[$typeName] = [];
            }
            $typeConstructors[$typeName][] = $constructor;
        }

        foreach ($typeConstructors as $typeName => $constructors) {
            $namespace = '';
            $name = $typeName;
            if (str_contains($typeName, '.')) {
                $parts = explode('.', $typeName);
                $name = array_pop($parts);
                $namespace = implode('.', $parts);
            }

            $this->types[$typeName] = new TLType(
                name: $name,
                namespace: $namespace,
                constructors: $constructors,
            );
        }
    }

    /**
     * Calculate the constructor ID of a line written without `#id`: the CRC32
     * of the line after Telegram's normalization. `name:flags.N?true` params
     * are left out (they only set a flag bit), `bytes` hashes as `string`,
     * braces are dropped and `Vector<T>` hashes as `Vector T`.
     */
    private function calculateCRC32(string $line): int
    {
        $normalized = preg_replace('/^([a-zA-Z0-9_.]+)#[0-9a-f]+/i', '$1', trim($line));
        $normalized = str_replace(';', '', $normalized);
        $normalized = preg_replace('/\s+[a-zA-Z0-9_]+:flags\d*\.\d+\?true(?=\s|$)/', '', $normalized);
        $normalized = preg_replace('/([:?])bytes(?=\s|$)/', '$1string', $normalized);
        $normalized = str_replace(['{', '}', '<', '>'], ['', '', ' ', ' '], $normalized);
        $normalized = trim(preg_replace('/\s+/', ' ', $normalized));

        return crc32($normalized) & 0xFFFFFFFF;
    }

    /**
     * Get all constructors
     * 
     * @return array<string, TLConstructor>
     */
    public function getConstructors(): array
    {
        return $this->constructors;
    }

    /**
     * Get constructor by name
     */
    public function getConstructor(string $name): ?TLConstructor
    {
        return $this->constructors[$name] ?? null;
    }

    /**
     * Get constructor by ID
     */
    public function getConstructorById(int $id): ?TLConstructor
    {
        return $this->constructorsById[$id] ?? null;
    }

    /**
     * Get all methods
     * 
     * @return array<string, TLMethod>
     */
    public function getMethods(): array
    {
        return $this->methods;
    }

    /**
     * Get method by name
     */
    public function getMethod(string $name): ?TLMethod
    {
        return $this->methods[$name] ?? null;
    }

    /**
     * Get method by ID
     */
    public function getMethodById(int $id): ?TLMethod
    {
        return $this->methodsById[$id] ?? null;
    }

    /**
     * Get all types
     * 
     * @return array<string, TLType>
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    /**
     * Get type by name
     */
    public function getType(string $name): ?TLType
    {
        return $this->types[$name] ?? null;
    }

    /**
     * Export parsed schema to array
     */
    public function toArray(): array
    {
        return [
            'constructors' => array_map(fn($c) => [
                'name' => $c->getFullName(),
                'id' => $c->id,
                'type' => $c->type,
                'params' => array_map(fn($p) => [
                    'name' => $p->name,
                    'type' => $p->type,
                    'optional' => $p->isOptional,
                    'flag_index' => $p->flagIndex,
                    'flag_field' => $p->flagField,
                    'vector' => $p->isVector,
                    'bare' => $p->isBare,
                ], $c->params),
            ], $this->constructors),
            'methods' => array_map(fn($m) => [
                'name' => $m->getFullName(),
                'id' => $m->id,
                'type' => $m->type,
                'params' => array_map(fn($p) => [
                    'name' => $p->name,
                    'type' => $p->type,
                    'optional' => $p->isOptional,
                    'flag_index' => $p->flagIndex,
                    'flag_field' => $p->flagField,
                    'vector' => $p->isVector,
                    'bare' => $p->isBare,
                ], $m->params),
            ], $this->methods),
        ];
    }

    /**
     * Export to JSON
     */
    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_PRETTY_PRINT);
    }

    /**
     * Load from cached JSON
     */
    public function loadFromJson(string $json): void
    {
        $this->readPlans = [];
        $data = json_decode($json, true);

        foreach ($data['constructors'] ?? [] as $c) {
            $params = array_map(fn($p) => new TLParameter(
                name: $p['name'],
                type: $p['type'],
                isOptional: $p['optional'] ?? false,
                flagIndex: $p['flag_index'] ?? null,
                flagField: $p['flag_field'] ?? null,
                isVector: $p['vector'] ?? false,
                isBare: $p['bare'] ?? false,
            ), $c['params'] ?? []);

            $namespace = '';
            $name = $c['name'];
            if (str_contains($c['name'], '.')) {
                $parts = explode('.', $c['name']);
                $name = array_pop($parts);
                $namespace = implode('.', $parts);
            }

            $constructor = new TLConstructor(
                name: $name,
                id: $c['id'],
                type: $c['type'],
                params: $params,
                namespace: $namespace,
            );
            $this->constructors[$constructor->getFullName()] = $constructor;
            $this->constructorsById[$c['id']] = $constructor;
        }

        foreach ($data['methods'] ?? [] as $m) {
            $params = array_map(fn($p) => new TLParameter(
                name: $p['name'],
                type: $p['type'],
                isOptional: $p['optional'] ?? false,
                flagIndex: $p['flag_index'] ?? null,
                flagField: $p['flag_field'] ?? null,
                isVector: $p['vector'] ?? false,
                isBare: $p['bare'] ?? false,
            ), $m['params'] ?? []);

            $namespace = '';
            $name = $m['name'];
            if (str_contains($m['name'], '.')) {
                $parts = explode('.', $m['name']);
                $name = array_pop($parts);
                $namespace = implode('.', $parts);
            }

            $method = new TLMethod(
                name: $name,
                id: $m['id'],
                type: $m['type'],
                params: $params,
                namespace: $namespace,
            );
            $this->methods[$method->getFullName()] = $method;
            $this->methodsById[$m['id']] = $method;
        }

        $this->buildTypes();
    }
}
