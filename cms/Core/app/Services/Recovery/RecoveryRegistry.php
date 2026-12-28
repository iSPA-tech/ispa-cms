<?php

declare(strict_types=1);

namespace Cms\Core\Services\Recovery;

use Cms\Core\Contracts\Recovery\RecoveryEntry;
use Illuminate\Contracts\Container\Container;
use Throwable;

/** Every recovery entry the enabled modules registered under {@see self::TAG}, keyed by entry key. */
class RecoveryRegistry
{
    public const TAG = 'cms.recovery.entries';

    /** @var array<string, RecoveryEntry>|null */
    private ?array $entries = null;

    public function __construct(private readonly Container $container)
    {
    }

    /** @return array<string, RecoveryEntry> */
    public function all(): array
    {
        if ($this->entries === null) {
            $this->entries = [];
            foreach ($this->container->tagged(self::TAG) as $entry) {
                if ($entry instanceof RecoveryEntry) {
                    $this->entries[$entry->key()] = $entry;
                }
            }
        }

        return $this->entries;
    }

    /** A failed check counts as work, so that the command runs and reports the reason. */
    public function hasWork(): bool
    {
        foreach ($this->all() as $entry) {
            try {
                if ($entry->hasWork()) {
                    return true;
                }
            } catch (Throwable) {
                return true;
            }
        }

        return false;
    }
}
