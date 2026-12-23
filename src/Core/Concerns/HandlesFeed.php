<?php

declare(strict_types=1);

namespace LaraGram\MTProto\Core\Concerns;

/**
 * The channel newsfeed (layers 235-237): posts from joined channels in one
 * timeline, "For You" recommendations, and the feed's settings. Available to
 * user sessions only, and only when the account has the newsfeed (it may need
 * Telegram Premium).
 *
 * Positions are `feedPosition` arrays (`date`, `peer`, `id`) taken from the
 * `max_position` / `min_position` / `read_max_position` of a previous page.
 *
 * @mixin \LaraGram\MTProto\Core\Client
 */
trait HandlesFeed
{
    /**
     * One page of the newsfeed, newest first: `feed.feedMessages` with the
     * page's messages, positions and the current `settings`. `$folderId`
     * limits it to the channels of a chat folder (0 = every joined channel).
     * Recognised $params: offset_position (start from that position),
     * offset_to_max_read (start from the last read post), add_offset (-99..0
     * to include newer posts), settings (`feedSourcesSettings`), hash.
     */
    public function getFeed(int $folderId = 0, int $limit = 50, array $params = []): mixed
    {
        return $this->invoke('feed.getFeed', array_merge([
            'filter_id' => $folderId,
            'add_offset' => 0,
            'limit' => $limit,
            'hash' => 0,
        ], $params));
    }

    /**
     * Mark the newsfeed (or a chat folder's feed) as read up to `$position`.
     */
    public function readFeed(array $position, int $folderId = 0): mixed
    {
        return $this->invoke('feed.readFeed', ['filter_id' => $folderId, 'max_position' => $position]);
    }

    /**
     * Recommended posts from channels: `feed.forYouFeed` with `items`
     * (single messages, albums, or an interest-category picker) and a
     * `recommendation_id`. `$query` narrows the recommendations; `$refresh`
     * asks for a fresh set when the user explicitly refreshed.
     */
    public function getForYouFeed(?string $query = null, int $limit = 50, bool $refresh = false): mixed
    {
        $params = ['limit' => $limit];
        if ($query !== null) {
            $params['query'] = $query;
        }
        if ($refresh) {
            $params['refresh'] = true;
        }

        return $this->invoke('feed.getForYou', $params);
    }

    /**
     * The interest categories used for recommendations and the ids the user
     * chose: `feed.interestCategories`, or `feed.interestCategoriesNotModified`
     * when `$hash` still matches.
     */
    public function getFeedInterests(int $hash = 0): mixed
    {
        return $this->invoke('feed.getInterestCategories', ['hash' => $hash]);
    }

    /**
     * Replace the interest categories chosen by the user.
     *
     * @param list<int> $categoryIds
     */
    public function setFeedInterests(array $categoryIds): mixed
    {
        return $this->invoke('feed.setInterestCategories', ['category_ids' => array_values($categoryIds)]);
    }

    /**
     * Tell Telegram whether a recommended post is interesting, to tune the
     * recommendations.
     */
    public function rateFeedPost(string|int|array $peer, int $msgId, bool $interesting = true): mixed
    {
        return $this->invoke($interesting ? 'feed.likePost' : 'feed.dislikePost', ['peer' => $peer, 'msg_id' => $msgId]);
    }

    /**
     * The newsfeed settings: `feedSettings` (exclude_archive, open_added,
     * expanded_view, filter_ids and the For You translation languages).
     */
    public function getFeedSettings(): mixed
    {
        return $this->invoke('feed.getSettings', []);
    }

    /**
     * Change how For You posts are translated: into `$translateTo`, except
     * posts already in one of `$doNotTranslate`. Pass nulls to clear them.
     * Returns the new `feedSettings`.
     *
     * @param list<string>|null $doNotTranslate
     */
    public function setForYouTranslation(?string $translateTo = null, ?array $doNotTranslate = null): mixed
    {
        $params = [];
        if ($translateTo !== null) {
            $params['translate_to_lang'] = $translateTo;
        }
        if ($doNotTranslate !== null) {
            $params['do_not_translate_langs'] = array_values($doNotTranslate);
        }

        return $this->invoke('feed.setForYouSettings', $params);
    }

    /**
     * Translate newsfeed posts to `$toLang`. Each post is a `[peer, msgId]`
     * pair, a plain string, or a raw `inputFeedPost` / `inputFeedPostText`.
     *
     * @param list<array|string> $posts
     */
    public function translateFeedPosts(array $posts, string $toLang): mixed
    {
        $input = [];
        foreach ($posts as $post) {
            $input[] = match (true) {
                is_string($post) => ['_' => 'inputFeedPostText', 'text' => ['_' => 'textWithEntities', 'text' => $post, 'entities' => []]],
                isset($post['_']) => $post,
                default => ['_' => 'inputFeedPost', 'peer' => $post[0] ?? $post['peer'], 'msg_id' => (int) ($post[1] ?? $post['msg_id'])],
            };
        }

        return $this->invoke('feed.translatePosts', ['posts' => $input, 'to_lang' => $toLang]);
    }

    /**
     * One page of the channels the user hid from the newsfeed:
     * `feed.hiddenChannels` with `items` (peer, hidden_at) and `next_offset`.
     */
    public function getHiddenFeedChannels(?string $query = null, string $offset = '', int $limit = 50): mixed
    {
        $params = ['offset' => $offset, 'limit' => $limit];
        if ($query !== null) {
            $params['query'] = $query;
        }

        return $this->invoke('feed.getHiddenChannels', $params);
    }

    /**
     * Hide a channel's posts from the newsfeed, or show them again.
     */
    public function hideFeedChannel(string|int|array $channel, bool $hidden = true): mixed
    {
        return $this->invoke('feed.setChannelHidden', ['channel' => $channel, 'hidden' => $hidden]);
    }
}
