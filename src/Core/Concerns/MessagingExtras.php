<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Core\Concerns;

use LaraGram\MTProto\Exceptions\MTProtoException;

/**
 * @mixin \LaraGram\MTProto\Core\Client
 */
trait MessagingExtras
{
    /** @var array<string,string> */
    private const CHAT_ACTIONS = [
        'typing' => 'sendMessageTypingAction',
        'cancel' => 'sendMessageCancelAction',
        'record_video' => 'sendMessageRecordVideoAction',
        'upload_video' => 'sendMessageUploadVideoAction',
        'record_audio' => 'sendMessageRecordAudioAction',
        'record_voice' => 'sendMessageRecordAudioAction',
        'upload_audio' => 'sendMessageUploadAudioAction',
        'upload_voice' => 'sendMessageUploadAudioAction',
        'upload_photo' => 'sendMessageUploadPhotoAction',
        'upload_document' => 'sendMessageUploadDocumentAction',
        'record_round' => 'sendMessageRecordRoundAction',
        'record_video_note' => 'sendMessageRecordRoundAction',
        'upload_round' => 'sendMessageUploadRoundAction',
        'upload_video_note' => 'sendMessageUploadRoundAction',
        'choose_sticker' => 'sendMessageChooseStickerAction',
        'choose_contact' => 'sendMessageChooseContactAction',
        'find_location' => 'sendMessageGeoLocationAction',
        'game' => 'sendMessageGamePlayAction',
    ];

    /** @var array<string,string> */
    private const MESSAGE_FILTERS = [
        'all' => 'inputMessagesFilterEmpty',
        'photos' => 'inputMessagesFilterPhotos',
        'videos' => 'inputMessagesFilterVideo',
        'photo_video' => 'inputMessagesFilterPhotoVideo',
        'documents' => 'inputMessagesFilterDocument',
        'links' => 'inputMessagesFilterUrl',
        'gifs' => 'inputMessagesFilterGif',
        'voice' => 'inputMessagesFilterVoice',
        'music' => 'inputMessagesFilterMusic',
        'chat_photos' => 'inputMessagesFilterChatPhotos',
        'round_voice' => 'inputMessagesFilterRoundVoice',
        'round_video' => 'inputMessagesFilterRoundVideo',
        'mentions' => 'inputMessagesFilterMyMentions',
        'locations' => 'inputMessagesFilterGeo',
        'contacts' => 'inputMessagesFilterContacts',
        'pinned' => 'inputMessagesFilterPinned',
        'polls' => 'inputMessagesFilterPoll',
    ];

    public function sendRichMessage(string|int|array $peer, string $content, string $format = 'markdown', array $params = []): mixed
    {
        $rich = match (strtolower($format)) {
            'markdown', 'md' => ['_' => 'inputRichMessageMarkdown', 'markdown' => $content],
            'html' => ['_' => 'inputRichMessageHTML', 'html' => $content],
            default => throw new MTProtoException("Unknown rich message format: {$format}"),
        };
        if (!empty($params['rtl'])) {
            $rich['rtl'] = true;
        }
        if (!empty($params['noautolink'])) {
            $rich['noautolink'] = true;
        }
        unset($params['rtl'], $params['noautolink']);

        return $this->invoke('messages.sendMessage', array_merge([
            'peer' => $peer,
            'message' => '',
            'rich_message' => $rich,
        ], $params));
    }

    /**
     * @param int|list<int> $ids
     */
    public function forwardMessages(string|int|array $fromPeer, string|int|array $toPeer, int|array $ids, array $params = []): mixed
    {
        return $this->invoke('messages.forwardMessages', array_merge([
            'from_peer' => $fromPeer,
            'to_peer' => $toPeer,
            'id' => is_array($ids) ? $ids : [$ids],
        ], $params));
    }

    /**
     * @param int|list<int> $ids
     */
    public function copyMessages(string|int|array $fromPeer, string|int|array $toPeer, int|array $ids, array $params = []): mixed
    {
        return $this->forwardMessages($fromPeer, $toPeer, $ids, array_merge(['drop_author' => true], $params));
    }

    /**
     * Transcribe an audio file without sending it to a chat. `$file` is a local
     * path or an already uploaded input file. While the result is `pending`,
     * its text is partial; the final text arrives through
     * `Client::onTranscribedAudioFile()` with the same `transcription_id`.
     */
    public function transcribeAudioFile(string|array $file): mixed
    {
        return $this->invoke('messages.transcribeAudioFile', [
            'file' => is_string($file) ? $this->uploadFile($file) : $file,
        ]);
    }

    /**
     * Send a voice or video message's media with its transcription as the
     * text. `$words` tells when each part of the text is spoken, so that apps
     * can follow the playback: a list of [text, milliseconds].
     *
     * @param array $media an InputMedia
     * @param string|list<array{0: string, 1: int}> $words the text, or its parts with their times
     */
    public function sendTranscribedMedia(string|int|array $peer, array $media, string|array $words, array $params = []): mixed
    {
        $text = $words;
        if (is_array($words)) {
            $text = '';
            $timestamps = [];
            foreach ($words as [$part, $time]) {
                if ($text !== '') {
                    $text .= ' ';
                }
                $timestamps[] = [
                    '_' => 'transcriptionTimestamp',
                    // Offsets in messages count UTF-16 units.
                    'offset' => intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2),
                    'time_ms' => (int) $time,
                ];
                $text .= $part;
            }
            if ($timestamps !== []) {
                $params += ['transcription_timestamps' => $timestamps];
            }
        }

        return $this->sendMedia($peer, $media, $text, ['transcribed' => true] + $params);
    }

    public function editMessage(string|int|array $peer, int $id, ?string $message = null, array $params = [], ?string $parse_mode = null): mixed
    {
        $call = ['peer' => $peer, 'id' => $id];
        if ($message !== null) {
            $call['message'] = $message;
        }
        if ($parse_mode !== null) {
            $call['parse_mode'] = $parse_mode;
        }

        return $this->invoke('messages.editMessage', array_merge($call, $params));
    }

    /**
     * @param int|list<int> $ids
     */
    public function getMessages(string|int|array $peer, int|array $ids): mixed
    {
        $list = is_array($ids) ? $ids : [$ids];

        if ($this->isChannelInput($this->inputPeerFor($peer))) {
            return $this->invoke('channels.getMessages', ['channel' => $peer, 'id' => $list]);
        }

        return $this->invoke('messages.getMessages', ['id' => $list]);
    }

    public function markAsRead(string|int|array $peer, int $maxId = 0): mixed
    {
        if ($this->isChannelInput($this->inputPeerFor($peer))) {
            return $this->invoke('channels.readHistory', ['channel' => $peer, 'max_id' => $maxId]);
        }

        return $this->invoke('messages.readHistory', ['peer' => $peer, 'max_id' => $maxId]);
    }

    /**
     * @param int|list<int> $ids
     */
    public function readMessageContents(string|int|array $peer, int|array $ids): mixed
    {
        $list = is_array($ids) ? $ids : [$ids];

        if ($this->isChannelInput($this->inputPeerFor($peer))) {
            return $this->invoke('channels.readMessageContents', ['channel' => $peer, 'id' => $list]);
        }

        return $this->invoke('messages.readMessageContents', ['id' => $list]);
    }

    public function sendChatAction(string|int|array $peer, string $action = 'typing', array $params = []): mixed
    {
        $ctor = self::CHAT_ACTIONS[strtolower($action)] ?? null;
        if ($ctor === null) {
            throw new MTProtoException("Unknown chat action: {$action}");
        }

        $actionObj = ['_' => $ctor];
        if (isset($params['progress'])) {
            $actionObj['progress'] = (int) $params['progress'];
        }

        $call = ['peer' => $peer, 'action' => $actionObj];
        if (isset($params['top_msg_id'])) {
            $call['top_msg_id'] = (int) $params['top_msg_id'];
        }

        return $this->invoke('messages.setTyping', $call);
    }

    public function sendTyping(string|int|array $peer): mixed
    {
        return $this->sendChatAction($peer, 'typing');
    }

    /**
     * @param int|null $until unix time the block ends at, null = until unblocked
     */
    public function blockUser(string|int|array $peer, ?int $until = null): mixed
    {
        return $this->invoke('contacts.block', $until === null
            ? ['id' => $peer]
            : ['id' => $peer, 'until_date' => $until]);
    }

    public function unblockUser(string|int|array $peer): mixed
    {
        return $this->invoke('contacts.unblock', ['id' => $peer]);
    }

    public function getFullChat(string|int|array $peer): mixed
    {
        $input = $this->inputPeerFor($peer);
        $ctor = $input['_'] ?? '';

        return match ($ctor) {
            'inputPeerChannel' => $this->invoke('channels.getFullChannel', ['channel' => $peer]),
            'inputPeerChat' => $this->invoke('messages.getFullChat', ['chat_id' => $input['chat_id']]),
            default => $this->invoke('users.getFullUser', ['id' => $peer]),
        };
    }

    public function getChatMember(string|int|array $peer, string|int|array $user): mixed
    {
        if (!$this->isChannelInput($this->inputPeerFor($peer))) {
            throw new MTProtoException('getChatMember() requires a supergroup or channel peer.');
        }

        return $this->invoke('channels.getParticipant', ['channel' => $peer, 'participant' => $user]);
    }

    /**
     * Search a chat. `$params['filter']` may be a name from
     * {@see MESSAGE_FILTERS} (photos, links, ...) or a MessagesFilter object.
     */
    public function searchMessages(string|int|array $peer, string $query = '', array $params = []): mixed
    {
        $params = $this->withMessagesFilter($params);

        return $this->invoke('messages.search', array_merge([
            'peer' => $peer,
            'q' => $query,
            'filter' => ['_' => 'inputMessagesFilterEmpty'],
            'min_date' => 0,
            'max_date' => 0,
            'offset_id' => 0,
            'add_offset' => 0,
            'limit' => 100,
            'max_id' => 0,
            'min_id' => 0,
            'hash' => 0,
        ], $params));
    }

    public function searchGlobal(string $query = '', array $params = []): mixed
    {
        $params = $this->withMessagesFilter($params);

        return $this->invoke('messages.searchGlobal', array_merge([
            'q' => $query,
            'filter' => ['_' => 'inputMessagesFilterEmpty'],
            'min_date' => 0,
            'max_date' => 0,
            'offset_rate' => 0,
            'offset_peer' => ['_' => 'inputPeerEmpty'],
            'offset_id' => 0,
            'limit' => 100,
        ], $params));
    }

    public function editFactCheck(string|int|array $peer, int $msgId, string $text): mixed
    {
        return $this->invoke('messages.editFactCheck', [
            'peer' => $peer,
            'msg_id' => $msgId,
            'text' => ['_' => 'textWithEntities', 'text' => $text, 'entities' => []],
        ]);
    }

    public function deleteHistory(string|int|array $peer, int $maxId = 0, bool $forEveryone = false): mixed
    {
        if ($this->isChannelInput($this->inputPeerFor($peer))) {
            $call = ['channel' => $peer, 'max_id' => $maxId];
            if ($forEveryone) {
                $call['for_everyone'] = true;
            }

            return $this->invoke('channels.deleteHistory', $call);
        }

        $call = ['peer' => $peer, 'max_id' => $maxId];
        if ($forEveryone) {
            $call['revoke'] = true;
        }

        return $this->drainAffectedHistory(fn () => $this->invoke('messages.deleteHistory', $call));
    }

    /**
     * Mark every mention in a chat, or in one forum topic, as read.
     */
    public function markMentionsRead(string|int|array $peer, ?int $topMsgId = null): mixed
    {
        return $this->drainAffectedHistory(fn () => $this->invoke('messages.readMentions', array_filter(
            ['peer' => $peer, 'top_msg_id' => $topMsgId],
            static fn ($value): bool => $value !== null,
        )));
    }

    /**
     * Mark every reaction in a chat, or in one forum topic, as read.
     */
    public function markReactionsRead(string|int|array $peer, ?int $topMsgId = null): mixed
    {
        return $this->drainAffectedHistory(fn () => $this->invoke('messages.readReactions', array_filter(
            ['peer' => $peer, 'top_msg_id' => $topMsgId],
            static fn ($value): bool => $value !== null,
        )));
    }

    /**
     * Translate messages of a chat to `$toLang`.
     *
     * @param int|list<int> $ids
     * @param array<string, mixed> $params Optional: tone, ref.
     */
    public function translateMessages(string|int|array $peer, int|array $ids, string $toLang, array $params = []): mixed
    {
        return $this->invoke('messages.translateText', array_merge([
            'peer' => $peer,
            'id' => is_array($ids) ? $ids : [$ids],
            'to_lang' => $toLang,
        ], $params));
    }

    /**
     * Fetch a sticker or emoji set by its short name or t.me link.
     */
    public function getStickerSetByName(string $name, int $hash = 0): mixed
    {
        return $this->invoke('messages.getStickerSet', [
            'stickerset' => [
                '_' => 'inputStickerSetShortName',
                'short_name' => preg_replace('~^(?:https?://)?t\.me/add(?:stickers|emoji)/~i', '', $name),
            ],
            'hash' => $hash,
        ]);
    }

    /**
     * @param int|list<int>|null $ids
     */
    public function getScheduledMessages(string|int|array $peer, int|array|null $ids = null): mixed
    {
        if ($ids === null) {
            return $this->invoke('messages.getScheduledHistory', ['peer' => $peer, 'hash' => 0]);
        }

        return $this->invoke('messages.getScheduledMessages', [
            'peer' => $peer,
            'id' => is_array($ids) ? $ids : [$ids],
        ]);
    }

    /**
     * @param int|list<int> $ids
     */
    public function sendScheduledMessages(string|int|array $peer, int|array $ids): mixed
    {
        return $this->invoke('messages.sendScheduledMessages', [
            'peer' => $peer,
            'id' => is_array($ids) ? $ids : [$ids],
        ]);
    }

    /**
     * @param int|list<int> $ids
     */
    public function deleteScheduledMessages(string|int|array $peer, int|array $ids): mixed
    {
        return $this->invoke('messages.deleteScheduledMessages', [
            'peer' => $peer,
            'id' => is_array($ids) ? $ids : [$ids],
        ]);
    }

    /**
     * Repeat a `messages.affectedHistory` call until Telegram reports that
     * nothing is left; large chats are processed one batch per call.
     */
    private function drainAffectedHistory(callable $call): mixed
    {
        $previous = PHP_INT_MAX;

        do {
            $result = $call();
            $offset = is_array($result) ? (int) ($result['offset'] ?? 0) : 0;
            $progressed = $offset < $previous;
            $previous = $offset;
        } while ($offset > 0 && $progressed);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function withMessagesFilter(array $params): array
    {
        if (isset($params['filter']) && is_string($params['filter'])) {
            $constructor = self::MESSAGE_FILTERS[strtolower($params['filter'])]
                ?? throw new MTProtoException("Unknown message filter: {$params['filter']}");
            $params['filter'] = ['_' => $constructor];
        }

        return $params;
    }

    /**
     * Compose or rewrite a rich message with AI (proofread / emojify / translate).
     *
     * `$text` is an `InputRichMessage` array (e.g. `inputRichMessageMarkdown`);
     * `$tone` is an `InputAiComposeTone` array (slug, id, or single-use prompt).
     *
     * @param array<string, mixed> $params Extra flags: proofread, emojify,
     *        translate_to_lang, tone.
     */
    public function composeRichMessageWithAI(array $text, array $params = []): mixed
    {
        return $this->invoke('messages.composeRichMessageWithAI', array_merge([
            'text' => $text,
        ], $params));
    }

    /**
     * Set the AI compose style used by default in a chat, or clear it by
     * passing null. `$style` is an `inputAiComposeStyle` array or its fields
     * (emojify, proofread, tone, to_lang).
     *
     * @param array<string, mixed>|null $style
     */
    public function setAiComposeStyle(string|int|array $peer, ?array $style = null): mixed
    {
        $params = ['peer' => $peer];
        if ($style !== null) {
            $params['style'] = isset($style['_']) ? $style : ['_' => 'inputAiComposeStyle'] + $style;
        }

        return $this->invoke('aicompose.setChatStyle', $params);
    }

    /**
     * The on-device speech recognition models (and their languages) newer
     * than `$version`.
     */
    public function getTranscriptionModels(int $version = 0): mixed
    {
        return $this->invoke('messages.getTranscriptionModels', ['version' => $version]);
    }

    /**
     * Translate a rich message (or a peer's existing message ids) to `$toLang`.
     *
     * Provide either `$params['text']` (a list of `InputRichMessage`) or
     * `$params['peer']` + `$params['id']` (message ids). Optional `$params['tone']`, `$params['ref']`.
     *
     * @param array<string, mixed> $params
     */
    public function translateRichMessage(string $toLang, array $params = []): mixed
    {
        return $this->invoke('messages.translateRichMessage', array_merge([
            'to_lang' => $toLang,
        ], $params));
    }

    /**
     * Request the WebView used to join a chat.
     *
     * @param array<string, mixed> $params Optional: theme_params.
     */
    public function requestChatJoinWebView(int $queryId, string $platform, array $params = []): mixed
    {
        return $this->invoke('messages.requestChatJoinWebView', array_merge([
            'query_id' => $queryId,
            'platform' => $platform,
        ], $params));
    }
}
