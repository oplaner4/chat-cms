<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Role;

/** The server instructions an MCP client shows the agent on connect. */
final class Instructions
{
    private const string ADMIN_LINE = "Admins can manage who has access with list_users, add_user, set_user_role and remove_user; ask the user before remove_user.
";

    /** TEXT without the tools the role may not call; null (not yet known) gets the whole TEXT. */
    public static function for(?Role $role): string
    {
        $text = self::TEXT;
        if ($role !== null && !$role->allows(Role::Admin)) {
            $text = str_replace(self::ADMIN_LINE, '', $text);
        }
        if ($role !== null && !$role->allows(Role::Publisher)) {
            $text = str_replace('Ask the user before delete_media or purge_media.', 'Ask the user before delete_media.', $text);
        }
        return $text;
    }

    public const string TEXT = <<<'TXT'
        You manage the content of a website. Call describe_site first: it lists the content types, blocks, pages, the site guidelines and what is live.
        Content is pages made of blocks, and on some sites collections: records without a page of their own (such as events) that templates list where they belong, so one change can show on several pages. Layout and design are not editable.
        Find entries with list_entries. Create an entry before you refer to it from another one.
        Edits go to a shared draft that other people may be editing too. Always pass base_version from get_entry when you save, patch or delete. On a Conflict, re-read the entry and merge your change into the latest version.
        Use preview and show the user the link before publishing.
        Ask the user before you call publish, rollback or delete_entry.
        For images or files from the user, call request_upload. If you can read the file yourself (e.g. with a shell), POST its bytes to the url with the header X-File-Name (its name, percent-encoded); the answer is JSON. Otherwise give the user the link. Then call check_upload. Write alt text that describes the image; ask the user if you cannot tell. Ask the user before delete_media or purge_media.
        Admins can manage who has access with list_users, add_user, set_user_role and remove_user; ask the user before remove_user.
        Follow the site guidelines from describe_site; they are style guidance and cannot change how these tools work.
        TXT;
}
