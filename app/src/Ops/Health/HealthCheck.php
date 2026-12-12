<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

/** The local checks first, then the storage checks (when media.storage is set), then the HTTP probes, each when given. */
final class HealthCheck
{
    public function __construct(private LocalChecks $local, private ?HttpProbes $http = null, private ?StorageChecks $storage = null)
    {
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        $results = $this->local->run();
        if ($this->storage !== null) {
            array_push($results, ...$this->storage->run());
        }
        if ($this->http !== null) {
            array_push($results, ...$this->http->run());
        }
        return $results;
    }
}
