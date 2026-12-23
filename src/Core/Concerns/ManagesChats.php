<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Core\Concerns;

use LaraGram\MTProto\Core\ChatRights;
use LaraGram\MTProto\Core\PeerResolver;
use LaraGram\MTProto\Exceptions\MTProtoException;

/**
 * @mixin \LaraGram\MTProto\Core\Client
 */
trait ManagesChats
{
    public function banChatMember(string|int|array $peer, string|int|array $user, int $until = 0): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.editBanned', [
                'channel' => $peer,
                'participant' => $user,
                'banned_rights' => ChatRights::banAll($until),
            ]);
        }

        return $this->invoke('messages.deleteChatUser', [
            'chat_id' => $this->basicChatId($input, __FUNCTION__),
            'user_id' => $user,
        ]);
    }

    public function unbanChatMember(string|int|array $peer, string|int|array $user): mixed
    {
        $this->assertChannel($peer, 'unbanChatMember');

        return $this->invoke('channels.editBanned', [
            'channel' => $peer,
            'participant' => $user,
            'banned_rights' => ChatRights::unban(),
        ]);
    }

    public function kickChatMember(string|int|array $peer, string|int|array $user): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            $this->invoke('channels.editBanned', [
                'channel' => $peer,
                'participant' => $user,
                'banned_rights' => ChatRights::banAll(0),
            ]);

            return $this->invoke('channels.editBanned', [
                'channel' => $peer,
                'participant' => $user,
                'banned_rights' => ChatRights::unban(),
            ]);
        }

        return $this->invoke('messages.deleteChatUser', [
            'chat_id' => $this->basicChatId($input, __FUNCTION__),
            'user_id' => $user,
        ]);
    }

    /**
     * @param list<string>|array<string,bool>|string $restrictions
     */
    public function restrictChatMember(string|int|array $peer, string|int|array $user, array|string $restrictions, int $until = 0): mixed
    {
        $this->assertChannel($peer, 'restrictChatMember');

        return $this->invoke('channels.editBanned', [
            'channel' => $peer,
            'participant' => $user,
            'banned_rights' => ChatRights::banned($restrictions, $until),
        ]);
    }

    /**
     * @see ChatRights::ADMIN_FLAGS
     *
     * @param list<string>|array<string,bool>|string $rights
     */
    public function promoteChatMember(string|int|array $peer, string|int|array $user, array|string $rights = [], string $rank = ''): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.editAdmin', [
                'channel' => $peer,
                'user_id' => $user,
                'admin_rights' => ChatRights::admin($rights),
                'rank' => $rank,
            ]);
        }

        return $this->invoke('messages.editChatAdmin', [
            'chat_id' => $this->basicChatId($input, __FUNCTION__),
            'user_id' => $user,
            'is_admin' => true,
        ]);
    }

    public function demoteChatMember(string|int|array $peer, string|int|array $user): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.editAdmin', [
                'channel' => $peer,
                'user_id' => $user,
                'admin_rights' => ChatRights::demote(),
                'rank' => '',
            ]);
        }

        return $this->invoke('messages.editChatAdmin', [
            'chat_id' => $this->basicChatId($input, __FUNCTION__),
            'user_id' => $user,
            'is_admin' => false,
        ]);
    }

    /**
     * @param string|int|array|list<string|int|array> $users
     */
    public function addChatMembers(string|int|array $peer, string|int|array $users, int $fwdLimit = 100): mixed
    {
        $input = $this->inputPeerFor($peer);
        $list = $this->userList($users);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.inviteToChannel', [
                'channel' => $peer,
                'users' => $list,
            ]);
        }

        $result = null;
        foreach ($list as $user) {
            $result = $this->invoke('messages.addChatUser', [
                'chat_id' => $this->basicChatId($input, __FUNCTION__),
                'user_id' => $user,
                'fwd_limit' => $fwdLimit,
            ]);
        }

        return $result;
    }

    /**
     * Join a public chat, or a private one by its invite link. With
     * `$forNews` a channel is joined hidden from the chat list, so its posts
     * show only in the newsfeed (layer 236; not for invite links).
     */
    public function joinChat(string|int|array $peer, bool $forNews = false): mixed
    {
        if (is_string($peer)) {
            $ref = $this->requireResolver()->parseReference($peer);
            if ($ref['kind'] === 'invite') {
                return $this->invoke('messages.importChatInvite', ['hash' => $ref['value']]);
            }
        }

        $params = ['channel' => $peer];
        if ($forNews) {
            $params['for_news'] = true;
        }

        return $this->invoke('channels.joinChannel', $params);
    }

    /**
     * Hide a joined channel from the chat list so its posts show only in the
     * newsfeed, or bring it back with `$newsOnly` false (layer 236).
     */
    public function setChannelNewsOnly(string|int|array $channel, bool $newsOnly = true): mixed
    {
        return $this->invoke('channels.editChannelNews', ['channel' => $channel, 'news' => $newsOnly]);
    }

    /**
     * Clear a chat's spam mark (`dialog.spam` / `peerSettings.spam`) and tell
     * Telegram it is not spam (layer 236).
     */
    public function reportNotSpam(string|int|array $peer): mixed
    {
        return $this->invoke('messages.reportNotSpam', ['peer' => $peer]);
    }

    public function leaveChat(string|int|array $peer): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.leaveChannel', ['channel' => $peer]);
        }

        return $this->invoke('messages.deleteChatUser', [
            'chat_id' => $this->basicChatId($input, __FUNCTION__),
            'user_id' => 'me',
        ]);
    }

    /**
     * @param list<string|int|array> $users
     */
    public function createGroup(string $title, array $users = []): mixed
    {
        return $this->invoke('messages.createChat', [
            'users' => $this->userList($users),
            'title' => $title,
        ]);
    }

    public function createSupergroup(string $title, string $about = ''): mixed
    {
        return $this->invoke('channels.createChannel', [
            'megagroup' => true,
            'title' => $title,
            'about' => $about,
        ]);
    }

    public function createChannel(string $title, string $about = ''): mixed
    {
        return $this->invoke('channels.createChannel', [
            'broadcast' => true,
            'title' => $title,
            'about' => $about,
        ]);
    }

    public function deleteChat(string|int|array $peer): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.deleteChannel', ['channel' => $peer]);
        }

        return $this->invoke('messages.deleteChat', ['chat_id' => $this->basicChatId($input, __FUNCTION__)]);
    }

    public function setChatTitle(string|int|array $peer, string $title): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.editTitle', ['channel' => $peer, 'title' => $title]);
        }

        return $this->invoke('messages.editChatTitle', ['chat_id' => $this->basicChatId($input, __FUNCTION__), 'title' => $title]);
    }

    public function setChatDescription(string|int|array $peer, string $about): mixed
    {
        return $this->invoke('messages.editChatAbout', ['peer' => $peer, 'about' => $about]);
    }

    public function setChatPhoto(string|int|array $peer, string $path): mixed
    {
        $photo = ['_' => 'inputChatUploadedPhoto', 'file' => $this->uploadFile($path)];

        return $this->applyChatPhoto($peer, $photo);
    }

    public function deleteChatPhoto(string|int|array $peer): mixed
    {
        return $this->applyChatPhoto($peer, ['_' => 'inputChatPhotoEmpty']);
    }

    public function pinMessage(string|int|array $peer, int $id, bool $silent = false, bool $oneSide = false): mixed
    {
        $params = ['peer' => $peer, 'id' => $id];
        if ($silent) {
            $params['silent'] = true;
        }
        if ($oneSide) {
            $params['pm_oneside'] = true;
        }

        return $this->invoke('messages.updatePinnedMessage', $params);
    }

    public function unpinMessage(string|int|array $peer, int $id): mixed
    {
        return $this->invoke('messages.updatePinnedMessage', [
            'peer' => $peer,
            'id' => $id,
            'unpin' => true,
        ]);
    }

    public function unpinAllMessages(string|int|array $peer): mixed
    {
        return $this->drainAffectedHistory(fn () => $this->invoke('messages.unpinAllMessages', ['peer' => $peer]));
    }

    /**
     * @param int|list<int> $ids
     */
    public function deleteChatMessages(string|int|array $peer, int|array $ids, bool $revoke = true): mixed
    {
        $ids = is_array($ids) ? $ids : [$ids];
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.deleteMessages', ['channel' => $peer, 'id' => $ids]);
        }

        return $this->invoke('messages.deleteMessages', ['id' => $ids, 'revoke' => $revoke]);
    }

    public function exportInviteLink(string|int|array $peer, array $params = []): mixed
    {
        return $this->invoke('messages.exportChatInvite', array_merge(['peer' => $peer], $params));
    }

    public function getInviteLinks(string|int|array $peer, array $params = []): mixed
    {
        return $this->invoke('messages.getExportedChatInvites', array_merge([
            'peer' => $peer,
            'admin_id' => $params['admin_id'] ?? 'me',
            'limit' => $params['limit'] ?? 100,
        ], array_diff_key($params, ['admin_id' => 0, 'limit' => 0])));
    }

    public function editInviteLink(string|int|array $peer, string $link, array $params = []): mixed
    {
        return $this->invoke('messages.editExportedChatInvite', array_merge([
            'peer' => $peer,
            'link' => $link,
        ], $params));
    }

    public function revokeInviteLink(string|int|array $peer, string $link): mixed
    {
        return $this->invoke('messages.editExportedChatInvite', [
            'peer' => $peer,
            'link' => $link,
            'revoked' => true,
        ]);
    }

    public function deleteInviteLink(string|int|array $peer, string $link): mixed
    {
        return $this->invoke('messages.deleteExportedChatInvite', ['peer' => $peer, 'link' => $link]);
    }

    /**
     * Set the default permissions of every member (`$restrictions` is a
     * {@see ChatRights::BANNED_FLAGS} list of what members may NOT do, or "all").
     *
     * @param list<string>|array<string,bool>|string $restrictions
     */
    public function setChatPermissions(string|int|array $peer, array|string $restrictions): mixed
    {
        return $this->invoke('messages.editChatDefaultBannedRights', [
            'peer' => $peer,
            'banned_rights' => ChatRights::banned($restrictions),
        ]);
    }

    /**
     * Set the slow mode delay of a supergroup in seconds (0 turns it off).
     */
    public function setSlowMode(string|int|array $peer, int $seconds): mixed
    {
        $this->assertChannel($peer, 'setSlowMode');

        return $this->invoke('channels.toggleSlowMode', ['channel' => $peer, 'seconds' => $seconds]);
    }

    /**
     * Forbid (or allow again) forwarding and saving the chat's messages.
     */
    public function setChatProtectedContent(string|int|array $peer, bool $enabled = true): mixed
    {
        return $this->invoke('messages.toggleNoForwards', ['peer' => $peer, 'enabled' => $enabled]);
    }

    /**
     * Make `$user` the owner of a group or channel you own (needs the 2FA password).
     */
    public function transferChatOwnership(string|int|array $peer, string|int|array $user, string $password): mixed
    {
        return $this->invoke('messages.editChatCreator', [
            'peer' => $peer,
            'user_id' => $user,
            'password' => $this->passwordCheck($password),
        ]);
    }

    /**
     * Get the t.me link of a supergroup or channel message.
     */
    public function getMessageLink(string|int|array $peer, int $msgId, bool $thread = false, bool $grouped = false): string
    {
        $this->assertChannel($peer, 'getMessageLink');

        $params = ['channel' => $peer, 'id' => $msgId];
        if ($thread) {
            $params['thread'] = true;
        }
        if ($grouped) {
            $params['grouped'] = true;
        }

        return (string) ($this->invoke('channels.exportMessageLink', $params)['link'] ?? '');
    }

    /**
     * Move chats to the archive.
     *
     * @param string|int|array|list<string|int|array> $peers
     */
    public function archiveChats(string|int|array $peers): mixed
    {
        return $this->moveToFolder($peers, 1);
    }

    /**
     * @param string|int|array|list<string|int|array> $peers
     */
    public function unarchiveChats(string|int|array $peers): mixed
    {
        return $this->moveToFolder($peers, 0);
    }

    /**
     * Mute a chat's notifications until `$until` (a unix time; forever by default).
     */
    public function muteChat(string|int|array $peer, int $until = 0x7FFFFFFF): mixed
    {
        return $this->invoke('account.updateNotifySettings', [
            'peer' => ['_' => 'inputNotifyPeer', 'peer' => $this->inputPeerFor($peer)],
            'settings' => ['_' => 'inputPeerNotifySettings', 'mute_until' => $until],
        ]);
    }

    public function unmuteChat(string|int|array $peer): mixed
    {
        return $this->muteChat($peer, 0);
    }

    /**
     * Approve a user's request to join.
     */
    public function approveJoinRequest(string|int|array $peer, string|int|array $user): mixed
    {
        return $this->invoke('messages.hideChatJoinRequest', ['peer' => $peer, 'user_id' => $user, 'approved' => true]);
    }

    public function declineJoinRequest(string|int|array $peer, string|int|array $user): mixed
    {
        return $this->invoke('messages.hideChatJoinRequest', ['peer' => $peer, 'user_id' => $user]);
    }

    /**
     * Approve every pending join request, or only those made through `$link`.
     */
    public function approveAllJoinRequests(string|int|array $peer, ?string $link = null): mixed
    {
        return $this->invoke('messages.hideAllChatJoinRequests', array_filter(
            ['peer' => $peer, 'link' => $link, 'approved' => true],
            static fn ($value): bool => $value !== null,
        ));
    }

    public function declineAllJoinRequests(string|int|array $peer, ?string $link = null): mixed
    {
        return $this->invoke('messages.hideAllChatJoinRequests', array_filter(
            ['peer' => $peer, 'link' => $link],
            static fn ($value): bool => $value !== null,
        ));
    }

    /**
     * Preview a chat from its invite link or hash without joining it.
     */
    public function checkInviteLink(string $link): mixed
    {
        $reference = $this->requireResolver()->parseReference($link);

        return $this->invoke('messages.checkChatInvite', [
            'hash' => $reference['kind'] === 'invite' ? $reference['value'] : $link,
        ]);
    }

    /**
     * Upgrade a basic group to a supergroup.
     */
    public function convertToSupergroup(string|int|array $peer): mixed
    {
        return $this->invoke('messages.migrateChat', [
            'chat_id' => $this->basicChatId($this->inputPeerFor($peer), __FUNCTION__),
        ]);
    }

    /**
     * Set the rank shown next to a member's name.
     */
    public function setChatMemberRank(string|int|array $peer, string|int|array $user, string $rank): mixed
    {
        return $this->invoke('messages.editChatParticipantRank', [
            'peer' => $peer,
            'participant' => $user,
            'rank' => $rank,
        ]);
    }

    /**
     * Delete every message a member sent in a supergroup.
     */
    public function deleteChatMemberMessages(string|int|array $peer, string|int|array $user): mixed
    {
        $this->assertChannel($peer, __FUNCTION__);

        return $this->drainAffectedHistory(fn () => $this->invoke('channels.deleteParticipantHistory', [
            'channel' => $peer,
            'participant' => $user,
        ]));
    }

    public function markChatUnread(string|int|array $peer, bool $unread = true): mixed
    {
        return $this->invoke('messages.markDialogUnread', ['peer' => $peer, 'unread' => $unread]);
    }

    public function pinChat(string|int|array $peer, bool $pinned = true): mixed
    {
        return $this->invoke('messages.toggleDialogPin', ['peer' => $peer, 'pinned' => $pinned]);
    }

    /**
     * @param string|int|array|list<string|int|array> $peers
     */
    private function moveToFolder(string|int|array $peers, int $folderId): mixed
    {
        return $this->invoke('folders.editPeerFolders', [
            'folder_peers' => array_map(
                fn ($peer): array => ['_' => 'inputFolderPeer', 'peer' => $this->inputPeerFor($peer), 'folder_id' => $folderId],
                $this->userList($peers),
            ),
        ]);
    }

    private function applyChatPhoto(string|int|array $peer, array $photo): mixed
    {
        $input = $this->inputPeerFor($peer);

        if ($this->isChannelInput($input)) {
            return $this->invoke('channels.editPhoto', ['channel' => $peer, 'photo' => $photo]);
        }

        return $this->invoke('messages.editChatPhoto', ['chat_id' => $this->basicChatId($input, __FUNCTION__), 'photo' => $photo]);
    }

    private function isChannelInput(array $input): bool
    {
        return ($input['_'] ?? '') === 'inputPeerChannel';
    }

    /**
     * @return array{_: string, ...}
     */
    private function inputPeerFor(string|int|array $peer): array
    {
        return $this->requireResolver()->resolveInputPeer($peer);
    }

    /**
     * The chat id of a basic group's input peer.
     */
    private function basicChatId(array $input, string $method): int
    {
        if (($input['_'] ?? '') !== 'inputPeerChat') {
            throw new MTProtoException("{$method}() requires a group, supergroup or channel peer.");
        }

        return (int) $input['chat_id'];
    }

    private function assertChannel(string|int|array $peer, string $method): void
    {
        if (!$this->isChannelInput($this->inputPeerFor($peer))) {
            throw new MTProtoException("{$method}() requires a supergroup or channel peer.");
        }
    }

    private function requireResolver(): PeerResolver
    {
        $resolver = $this->getResolver();
        if ($resolver === null) {
            throw new MTProtoException('Peer resolver unavailable - no peer database is configured.');
        }

        return $resolver;
    }

    /**
     * @param string|int|array|list<string|int|array> $users
     * @return list<string|int|array>
     */
    private function userList(string|int|array $users): array
    {
        if (is_array($users) && !isset($users['_']) && array_is_list($users)) {
            return $users;
        }

        return [$users];
    }
}
