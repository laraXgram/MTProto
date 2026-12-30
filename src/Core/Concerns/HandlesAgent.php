<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Core\Concerns;

use Generator;

/**
 * AI providers connected to the account with the user's own API key (layer
 * 239), used by Telegram's AI features. User sessions only; accounts without
 * access get AGENT_NOT_AVAILABLE.
 *
 * Every method that changes something returns the new `agent.settings`: the
 * connected `keys` (provider, last 4 characters, date), `active_provider`,
 * `model`, `model_name` and `effort`.
 *
 * @mixin \LaraGram\MTProto\Core\Client
 */
trait HandlesAgent
{
    /**
     * The providers that can be connected: `agent.providers`, each with its
     * `id`, `title` and `key_url` (where to create a key). Pass the `hash` of
     * an earlier result to get `agent.providersNotModified` when it is current.
     */
    public function getAgentProviders(int $hash = 0): mixed
    {
        return $this->invoke('agent.getProviders', ['hash' => $hash]);
    }

    public function getAgentSettings(): mixed
    {
        return $this->invoke('agent.getSettings', []);
    }

    /**
     * Lazily yield the models of a provider. `$query` searches them, for
     * providers with `models_searchable`.
     *
     * @return Generator<int, array> `agentModel` objects
     */
    public function iterateAgentModels(string $provider, string $query = '', ?int $limit = null, int $pageSize = 20): Generator
    {
        $params = ['provider' => $provider];
        if ($query !== '') {
            $params['query'] = $query;
        }

        return $this->pageByNextOffset('agent.getModels', $params, 'models', $limit, $pageSize);
    }

    /**
     * Connect a provider. The API key is handed to Telegram, which stores it.
     */
    public function connectAgentProvider(string $provider, string $key): mixed
    {
        return $this->invoke('agent.connect', ['provider' => $provider, 'key' => $key]);
    }

    public function disconnectAgentProvider(string $provider): mixed
    {
        return $this->invoke('agent.disconnect', ['provider' => $provider]);
    }

    /**
     * Use another connected provider.
     */
    public function setAgentProvider(string $provider): mixed
    {
        return $this->invoke('agent.setActiveProvider', ['provider' => $provider]);
    }

    /**
     * Use another model of the active provider, by its id.
     */
    public function setAgentModel(string $model): mixed
    {
        return $this->invoke('agent.setModel', ['model' => $model]);
    }

    /**
     * @param string $effort "fast", "medium", "expert" or "ultra", for models with `effort_supported`
     */
    public function setAgentEffort(string $effort): mixed
    {
        return $this->invoke('agent.setEffort', ['effort' => strtolower($effort)]);
    }
}
