<?php

namespace ErnestDefoe\TrustLevels\Integration;

use Flarum\User\User;
use FoF\AntiSpam\Api\SfsClient;

/**
 * FoF Anti Spam's own StopForumSpam client: its cache, its timeouts, and its
 * "send the email hashed" setting, so a recheck sends exactly what sign-up
 * sent. Only the email and the sign-up address go out (never the username).
 * A blacklisted email counts as 100.
 */
class FofSfs implements SfsLookup
{
    public function __construct(private SfsClient $client)
    {
    }

    public function check(User $user): ?array
    {
        $ip = $user->getAttribute('registration_ip');
        $ip = is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;

        $response = $this->client->check($ip, $user->email ?: null, null);

        if (! $response->success) {
            return null;
        }

        $fields = [];
        foreach (['email' => $response->email, 'ip' => $response->ip] as $name => $field) {
            if ($field !== null && ($field->blacklisted || $field->confidence)) {
                $fields[$name] = $field->blacklisted ? 100.0 : (float) $field->confidence;
            }
        }

        return ['confidence' => $fields ? max($fields) : 0.0, 'fields' => $fields];
    }
}
