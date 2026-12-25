<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Env;
use Tests\TestCase;

/**
 * Without a session time zone PostgreSQL reads the local wall time that the application writes into a `timestamptz` column as UTC,
 * so a post published now is "in the future" for seven hours when PHP compares the dates.
 */
final class PostgresTimezoneConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        Env::getRepository()->clear('DB_TIMEZONE');
        parent::tearDown();
    }

    public function test_a_site_can_choose_the_session_time_zone(): void
    {
        Env::getRepository()->set('DB_TIMEZONE', 'Asia/Ho_Chi_Minh');

        self::assertSame('Asia/Ho_Chi_Minh', $this->postgres()['timezone'] ?? null);
    }

    public function test_a_site_that_chooses_nothing_keeps_the_time_zone_its_data_was_written_in(): void
    {
        Env::getRepository()->clear('DB_TIMEZONE');

        // Not the "+07:00" of the MySQL connections: that would move every stored moment of the existing PostgreSQL sites.
        self::assertFalse(isset($this->postgres()['timezone']));
    }

    /** @return array<string, mixed> */
    private function postgres(): array
    {
        return (require config_path('database.php'))['connections']['pgsql'];
    }
}
