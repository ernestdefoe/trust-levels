<?php

namespace ErnestDefoe\TrustLevels\Watch;

use ErnestDefoe\TrustLevels\Access\Exempt;
use ErnestDefoe\TrustLevels\Config;
use ErnestDefoe\TrustLevels\Http\RememberActor;
use ErnestDefoe\TrustLevels\Names;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\Event\Saving as UserSaving;
use Flarum\User\User;

/**
 * Links in profile fields are refused for watched members (New and Basic by
 * default), when they edit their own profile: fof/user-bio's bio, the
 * nickname (flarum/nicknames) and fof/masquerade's fields, where a URL-type
 * field is refused outright. Staff editing someone's profile are not checked.
 *
 * The user listener reads only the attributes sent, so it is always on and
 * costs nothing when no bio or nickname is sent; the Masquerade one is
 * registered only while Masquerade is on (extend.php).
 */
class ProfileWatch
{
    /** User attributes that are free text other members see. */
    private const ATTRIBUTES = ['bio', 'nickname'];

    public function __construct(
        private Config $config,
        private Exempt $exempt,
        private TranslatorInterface $translator,
        private Names $names,
        private RememberActor $request,
    ) {
    }

    /** Core's user Saving: the attributes as sent, before any extension stores them. */
    public function userSaving(UserSaving $event): void
    {
        $attributes = (array) ($event->data['attributes'] ?? []);

        foreach (self::ATTRIBUTES as $key) {
            if (isset($attributes[$key]) && is_string($attributes[$key]) && Links::inText($attributes[$key])
                && $this->watched($event->actor, $event->user)) {
                $this->refuse($key, $event->actor);
            }
        }
    }

    /** fof/masquerade: Eloquent `saving` on an answer, inside its save transaction. */
    public function answerSaving(object $answer): void
    {
        $actor = $this->request->actor;

        if (! $actor || ! $answer->isDirty('content') || ! is_string($answer->content) || $answer->content === '') {
            return;
        }

        // The member first (columns already loaded), then the field: reading it costs a query.
        if ($answer->user instanceof User && $this->watched($actor, $answer->user)
            && (Links::inText($answer->content) || ($answer->field->type ?? null) === 'url')) {
            $this->refuse('answer', $actor);
        }
    }

    private function watched(User $actor, User $user): bool
    {
        // Signing up: a nickname with a link is refused like any New member's.
        if (! $user->exists) {
            return $this->config->watch('profiles') && $this->config->watched(0);
        }

        return ! $actor->isGuest() && (int) $actor->id === (int) $user->id && $this->config->watch('profiles')
            && $this->config->watched($this->exempt->level($actor)) && ! $this->exempt->is($actor);
    }

    private function refuse(string $key, User $actor): never
    {
        throw new ValidationException([$key => $this->translator->trans('ernestdefoe-trust-levels.api.watch.profile_links', [
            '{level}' => $this->names->name($this->exempt->level($actor)),
            '{unlocked}' => $this->names->name($this->config->watch('below')),
        ])]);
    }
}
