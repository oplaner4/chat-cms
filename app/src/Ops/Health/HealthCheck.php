<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

/** The local checks first, then the HTTP probes (Task 6's HttpProbes, whose run() returns list<CheckResult>) when given. */
final class HealthCheck
{
    public function __construct(private LocalChecks $local, private ?HttpProbes $http = null)
    {
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        $results = $this->local->run();
        if ($this->http !== null) {
            array_push($results, ...$this->http->run());
        }
        return $results;
    }
}
