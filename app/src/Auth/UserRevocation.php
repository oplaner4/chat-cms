<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Store\AuditLog;

/** Ends every sign-in of one person: their token families and browser sessions (audit 'user.revoked'). */
final class UserRevocation
{
    public function __construct(private TokenFamilies $families, private BrowserSessions $sessions, private AuditLog $audit)
    {
    }

    /**
     * @param string $user "provider:id"
     * @return array{families:int, sessions:int}
     */
    public function revoke(string $user): array
    {
        $families = $this->families->revokeByUser($user);
        $sessions = $this->sessions->endAllFor($user);
        $this->audit->append(null, 'user.revoked', ['user' => $user, 'families' => $families, 'sessions' => $sessions]);
        return ['families' => $families, 'sessions' => $sessions];
    }
}
