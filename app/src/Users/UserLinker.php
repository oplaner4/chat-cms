<?php

declare(strict_types=1);

namespace ChatCms\Users;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Store\AuditLog;

/** Gives a pending chat-managed entry the provider account of the person who signs in with its trusted e-mail. */
final class UserLinker
{
    public function __construct(
        private UserStore $users,
        private Config $config,
        private AuditLog $audit,
        private Clock $clock,
    ) {
    }

    /** True when a pending entry got this identity. Linking happens once; the entry is re-checked under the lock. */
    public function link(Identity $who): bool
    {
        $email = EmailTrust::trusted($who, $this->config->trustedEmailDomains());
        if ($email === null) {
            return false;
        }
        $at = $this->clock->now()->format('Y-m-d\TH:i:s\Z');
        $id = $who->provider . ':' . $who->uid;
        $linked = $this->users->update(static function (array $all) use ($who, $email, $at, $id): array {
            // One account links one entry: a second callback of the same identity must not take another.
            foreach ($all as $u) {
                if ($u->id() === $id) {
                    return [$all, false];
                }
            }
            foreach ($all as $i => $u) {
                if ($u->email === $email && $u->pending()) {
                    $all[$i] = $u->linked($who->provider, $who->uid, $who->displayName, $at);
                    return [$all, true];
                }
            }
            return [$all, false];
        });
        if ($linked === true) {
            $this->audit->append(null, 'user.linked', ['email' => $email, 'id' => $id]);
        }
        return $linked === true;
    }
}
