<?php

declare(strict_types=1);

namespace ChatCms\Users;

use ChatCms\Auth\Upstream\Identity;

/** Decides whether an e-mail reported by a sign-in provider may be used to link a chat-managed person. */
final class EmailTrust
{
    /**
     * The normalised e-mail when the provider verified it or its domain is trusted (exact match, no subdomains).
     *
     * @param list<string> $domains lower-case domains
     */
    public static function trusted(Identity $who, array $domains): ?string
    {
        if ($who->email === null) {
            return null;
        }
        $email = UserStore::normaliseEmail($who->email);
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return null;
        }
        if ($who->emailVerified === true || in_array(substr($email, $at + 1), $domains, true)) {
            return $email;
        }
        return null;
    }
}
