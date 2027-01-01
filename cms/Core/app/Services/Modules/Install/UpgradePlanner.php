<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Services\Modules\Install;

use App\Support\Modules\RuntimePrecedence;

/**
 * Which updates bring this site to the newest versions, in which order, and what stands in the way of the rest.
 *
 * It plans by doing: from the installed state it takes one update at a time that the installer would accept at that
 * moment (what the version needs is there, and every module that is on accepts it), until nothing more can move. So
 * every step of a plan is a step the site really can take, also when a module has to pass an older version first. Core
 * goes as early as it can; a module goes before Core only when the module in use does not work with the new Core. Same
 * input, same plan.
 *
 * It changes nothing and reads nothing: {@see UpgradePlanInput} collects the state of a site. A plan is not a permit
 * either. Each update still checks the site again when it runs ({@see InstallPreflight}, CoreUpgrader), and
 * `fingerprint` tells whether the site is still the one that was planned for.
 *
 * Input:
 *  installed: {cms: string, core: {version, api}, modules: {<Name>: {version: ?string, api, requires, enabled, updatable, handover, own_copy, packaged}}}
 *  offered:   {core: ?{version: string, module: ?{version, api}}, modules: {<Name>: list<{version, api, requires, revoked, irreversible, php_min}>}}
 */
final class UpgradePlanner
{
    public const MISSING = 'missing';
    public const DISABLED = 'disabled';
    public const VERSION = 'version';
    public const API = 'api';
    public const DEPENDENT = 'dependent';
    public const PHP = 'php';
    public const PUBLISHER = 'not_updatable';
    public const CORE_RANGE = 'core_range';

    private const CORE = 'Core';

    public function __construct(private readonly string $phpVersion = PHP_VERSION)
    {
    }

    /**
     * @param array<string, mixed> $installed
     * @param array<string, mixed> $offered
     *
     * @return array{complete: bool, core: array<string, mixed>, steps: list<array<string, mixed>>, blocked: list<array<string, mixed>>, cycles: list<list<string>>, fingerprint: string}
     */
    public function plan(array $installed, array $offered): array
    {
        ksort($installed['modules'], SORT_STRING | SORT_FLAG_CASE);
        $state = ['core' => $installed['core'], 'modules' => $installed['modules']];
        $target = $offered['core'] ?? null;
        $coreAhead = $target !== null && ModuleVersionConstraint::compare($target['version'], $installed['cms']) > 0;
        $newCore = $coreAhead ? ($target['module'] ?? null) : null;
        $steps = [];

        while (true) {
            if ($coreAhead && ($newCore === null || $this->refusingCore($state, $newCore) === [])) {
                $steps[] = $this->step(self::CORE, $installed['cms'], $target['version'], ['unchecked' => $newCore === null]);
                $state['core'] = $newCore ?? $state['core'];
                [$coreAhead, $newCore] = [false, null];

                continue;
            }
            $next = $this->nextModule($state, $offered['modules'], $newCore);
            if ($next === null) {
                break;
            }
            [$name, $version, $before] = $next;
            $steps[] = $this->step($name, $state['modules'][$name]['version'], $version['version'], [
                'irreversible' => InstallPreflight::isIrreversible($version['irreversible'] ?? false),
                'before_core' => $before,
            ]);
            $state['modules'][$name] = ['version' => $version['version'], 'api' => $version['api'] ?? 1, 'requires' => (array) $version['requires']] + $state['modules'][$name];
        }

        $blocked = $this->blocked($state, $offered['modules']);
        $refusing = $coreAhead ? $this->refusingCore($state, $newCore) : [];

        return [
            'complete' => ! $coreAhead && $blocked === [],
            'core' => [
                'from' => $installed['cms'],
                'to' => $target['version'] ?? $installed['cms'],
                'reachable' => ! $coreAhead,
                'refused_by' => $refusing,
            ],
            'steps' => $steps,
            'blocked' => $blocked,
            'cycles' => $this->cycles($blocked),
            'fingerprint' => self::fingerprint($installed),
        ];
    }

    /**
     * What the installed state is, in a few characters: a plan made for another state is out of date.
     *
     * @param array<string, mixed> $installed
     */
    public static function fingerprint(array $installed): string
    {
        $facts = ['cms' => $installed['cms'], 'core' => [$installed['core']['version'], $installed['core']['api']]];
        foreach ($installed['modules'] as $name => $module) {
            $facts['modules'][$name] = [$module['version'], $module['api'], $module['enabled']];
        }
        if (isset($facts['modules'])) {
            ksort($facts['modules'], SORT_STRING);
        }

        return substr(hash('sha256', (string) json_encode($facts)), 0, 16);
    }

    /**
     * Whether $version could be installed in $state: [] when it could, else every reason why not.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $version
     *
     * @return list<array{reason: string, module: string, constraint: ?string, found: ?string}>
     */
    private function reasons(array $state, string $name, array $version): array
    {
        $out = [];
        if (($state['modules'][$name]['updatable'] ?? true) === false) {
            $out[] = ['reason' => self::PUBLISHER, 'module' => $name, 'constraint' => null, 'found' => null];
        }
        $php = $version['php_min'] ?? null;
        if (is_string($php) && $php !== '' && version_compare($this->phpVersion, $php, '<')) {
            $out[] = ['reason' => self::PHP, 'module' => $name, 'constraint' => $php, 'found' => $this->phpVersion];
        }
        if (($state['modules'][$name]['handover'] ?? false)
            && in_array(trim(ModuleVersionConstraint::constraintFor((array) $version['requires'], self::CORE) ?? ''), ['', '*'], true)) {
            $out[] = ['reason' => self::CORE_RANGE, 'module' => $name, 'constraint' => null, 'found' => null];
        }
        foreach (ModuleVersionConstraint::parseRequires((array) $version['requires']) as $needed => $constraint) {
            [$needed, $found] = $this->present($state, $needed);
            $reason = match (true) {
                $found === null => self::MISSING,
                ! ($found['enabled'] ?? true) => self::DISABLED,
                default => $this->misfit($found, $constraint),
            };
            if ($reason !== null) {
                $out[] = ['reason' => $reason, 'module' => $needed, 'constraint' => $constraint, 'found' => $found['version'] ?? null];
            }
        }
        foreach ($state['modules'] as $other => $module) {
            $constraint = $other === $name || ! $module['enabled'] ? null : ModuleVersionConstraint::constraintFor((array) $module['requires'], $name);
            if ($constraint !== null && ! ModuleVersionConstraint::satisfies($version['version'], $constraint, $version['api'] ?? 1)) {
                $out[] = ['reason' => self::DEPENDENT, 'module' => (string) $other, 'constraint' => $constraint, 'found' => $module['version']];
            }
        }

        return $out;
    }

    /**
     * `api`, `version` or null: why a module that is there does not meet a constraint.
     *
     * @param array{version: ?string, api: int} $found
     */
    private function misfit(array $found, string $constraint): ?string
    {
        if (! in_array($found['api'], RuntimePrecedence::acceptedApis($constraint), true)) {
            return self::API;
        }

        return trim($constraint) === '*' || ($found['version'] !== null && ModuleVersionConstraint::satisfies($found['version'], $constraint, $found['api'])) ? null : self::VERSION;
    }

    /**
     * The installed module a `requires` entry names, by its own spelling.
     *
     * @param array<string, mixed> $state
     *
     * @return array{0: string, 1: array<string, mixed>|null}
     */
    private function present(array $state, string $needed): array
    {
        if (ModuleVersionConstraint::sameModule($needed, self::CORE)) {
            return [self::CORE, $state['core']];
        }
        foreach ($state['modules'] as $name => $module) {
            if (ModuleVersionConstraint::sameModule((string) $name, $needed)) {
                return [(string) $name, $module];
            }
        }

        return [$needed, null];
    }

    /**
     * Modules that do not work with $core: [] when Core can go. The same modules as CoreUpgrader::modulesRefusing()
     * asks: every one that is on, except those the Core package brings itself (`packaged`), and one that runs from its
     * own update above a release copy (`own_copy`) also while it is off.
     *
     * @param array<string, mixed> $state
     * @param array{version: string, api: int}|null $core
     *
     * @return list<array{module: string, version: ?string, constraint: string, reason: string}>
     */
    private function refusingCore(array $state, ?array $core): array
    {
        $out = [];
        foreach ($core === null ? [] : $state['modules'] as $name => $module) {
            $asked = ($module['own_copy'] ?? false) || ($module['enabled'] && ! ($module['packaged'] ?? false));
            $constraint = $asked ? ModuleVersionConstraint::constraintFor((array) $module['requires'], self::CORE) ?? '*' : null;
            $reason = $constraint === null ? null : $this->misfit($core, $constraint);
            if ($reason !== null) {
                $out[] = ['module' => (string) $name, 'version' => $module['version'], 'constraint' => $constraint, 'reason' => $reason];
            }
        }

        return $out;
    }

    /**
     * The next module update: [name, version, before Core], or null when no module can move.
     *
     * While Core waits, first a module that stops refusing it, then any module that may be what such a module waits for.
     * Nothing that refuses the new Core is installed on the way. Without Core in the way, a module whose newest version
     * fits goes straight there; one step in between is taken only when no module can.
     *
     * @param array<string, mixed>                       $state
     * @param array<string, list<array<string, mixed>>>  $offers
     * @param array{version: string, api: int}|null      $newCore the Core that still waits, null when none does
     *
     * @return array{0: string, 1: array<string, mixed>, 2: bool}|null
     */
    private function nextModule(array $state, array $offers, ?array $newCore): ?array
    {
        $refusing = array_column($this->refusingCore($state, $newCore), 'module');
        $found = [];
        foreach (array_keys($state['modules']) as $name) {
            $versions = $this->newer($state['modules'][$name], $offers[$name] ?? []);
            foreach ($versions as $i => $version) {
                $fitsCore = $newCore === null || $this->misfit($newCore, ModuleVersionConstraint::constraintFor((array) $version['requires'], self::CORE) ?? '*') === null;
                if ($fitsCore && $this->reasons($state, (string) $name, $version) === []) {
                    $rank = $newCore !== null ? (in_array($name, $refusing, true) ? 0 : 1) : ($i === 0 ? 0 : 1);
                    $found[$rank] ??= [(string) $name, $version, $newCore !== null];
                    break;
                }
            }
        }

        return $found[0] ?? $found[1] ?? null;
    }

    /**
     * Offered versions above the installed one, newest first, without revoked ones.
     *
     * @param array<string, mixed>       $module
     * @param list<array<string, mixed>> $versions
     *
     * @return list<array<string, mixed>>
     */
    private function newer(array $module, array $versions): array
    {
        $newer = array_filter($versions, static fn (array $version): bool => ! ($version['revoked'] ?? false)
            && $module['version'] !== null && ModuleVersionConstraint::compare($version['version'], $module['version']) > 0);
        usort($newer, static fn (array $a, array $b): int => ModuleVersionConstraint::compare($b['version'], $a['version']));

        return $newer;
    }

    /**
     * Modules whose newest version is still out of reach, with the reasons.
     *
     * @param array<string, mixed>                      $state
     * @param array<string, list<array<string, mixed>>> $offers
     *
     * @return list<array{module: string, from: ?string, to: string, reasons: list<array<string, mixed>>}>
     */
    private function blocked(array $state, array $offers): array
    {
        $out = [];
        foreach ($state['modules'] as $name => $module) {
            $newest = $this->newer($module, $offers[$name] ?? [])[0] ?? null;
            if ($newest !== null) {
                $out[] = ['module' => (string) $name, 'from' => $module['version'], 'to' => $newest['version'], 'reasons' => $this->reasons($state, (string) $name, $newest)];
            }
        }

        return $out;
    }

    /**
     * Groups of blocked modules that wait for each other; only their publisher can break such a circle.
     *
     * @param list<array<string, mixed>> $blocked
     *
     * @return list<list<string>>
     */
    private function cycles(array $blocked): array
    {
        $waits = [];
        foreach ($blocked as $row) {
            $waits[$row['module']] = array_values(array_unique(array_column($row['reasons'], 'module')));
        }
        $reach = static function (string $from) use ($waits): array {
            $seen = [];
            $open = $waits[$from];
            while ($open !== []) {
                $name = array_pop($open);
                if (isset($waits[$name]) && ! isset($seen[$name])) {
                    $seen[$name] = true;
                    $open = array_merge($open, $waits[$name]);
                }
            }

            return $seen;
        };
        $reached = array_map($reach, array_combine(array_keys($waits), array_keys($waits)));
        $groups = [];
        foreach ($reached as $name => $seen) {
            if (! isset($seen[$name])) {
                continue;
            }
            $group = array_values(array_filter(array_keys($seen), static fn (string $other): bool => isset($reached[$other][$name])));
            sort($group, SORT_STRING);
            $groups[implode(',', $group)] = $group;
        }
        ksort($groups, SORT_STRING);

        return array_values($groups);
    }

    /**
     * @param array<string, mixed> $facts
     *
     * @return array<string, mixed>
     */
    private function step(string $name, ?string $from, string $to, array $facts): array
    {
        return ['module' => $name, 'from' => $from, 'to' => $to] + $facts;
    }
}
