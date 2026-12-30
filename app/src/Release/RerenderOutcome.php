<?php

declare(strict_types=1);

namespace ChatCms\Release;

/** What ReleaseService::rerenderIfChanged() did. */
enum RerenderOutcome
{
    /** The caller's check under the publish lock said no. */
    case NotDue;
    /** Templates or schema differ from the live release: a person has to re-render first. */
    case CodeChanged;
    /** The pages came out the same, so there is no new release. */
    case Unchanged;
    /** A new automatic release is live. */
    case Released;
}
