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
use Illuminate\Support\Str;

/**
 * Module version constraints (no composer/semver on the site).
 *
 * The rule itself is {@see RuntimePrecedence::satisfies()}: the boot path and the deploy scripts need it without the
 * application, and a second copy of it here could decide differently. This class adds what only the application needs:
 * reading a `requires` value and comparing module names.
 */
final class ModuleVersionConstraint
{
    /**
     * True when a module of $version with API major $api satisfies $constraint.
     */
    public static function satisfies(string $version, string $constraint, int $api = 1): bool
    {
        return RuntimePrecedence::satisfies($version, $constraint, $api);
    }

    /**
     * True when $version is a pre-CalVer number: a four-digit year followed by a month segment above 12.
     */
    public static function isLegacy(string $version): bool
    {
        return RuntimePrecedence::isLegacyVersion($version);
    }

    /**
     * Order of two concrete versions (-1, 0, 1), with legacy numbers below every CalVer version (among themselves
     * they keep their plain order). Use it, not version_compare(), wherever an install or upgrade decision compares
     * two Core or module versions.
     */
    public static function compare(string $a, string $b): int
    {
        return RuntimePrecedence::compareVersions($a, $b);
    }

    /**
     * Normalise a module `requires` value into module name => constraint.
     *
     * List form (`["Content", "Product"]`) means any version; object form (`{"Content": ">=2026.03.0"}`) carries a
     * constraint. Names are studly-cased the way ModuleController does. Invalid entries are ignored.
     *
     * @param array<array-key, mixed> $requires
     *
     * @return array<string, string>
     */
    public static function parseRequires(array $requires): array
    {
        $out = [];
        foreach ($requires as $key => $value) {
            if (is_int($key)) {
                if (is_string($value) && $value !== '') {
                    $out[Str::studly($value)] = '*';
                }

                continue;
            }
            $out[Str::studly((string) $key)] = is_string($value) && trim($value) !== '' ? trim($value) : '*';
        }

        return $out;
    }

    /**
     * Constraint that a `requires` value puts on $module, or null when it does not require it.
     *
     * Module names are compared without case: manifests write `questionbank` while the module is `QuestionBank`, and
     * studly-casing the entry (`Questionbank`) never equals a name with an inner capital. Use this, not a
     * key lookup in {@see self::parseRequires()}, wherever a module name meets a `requires` entry.
     *
     * @param array<array-key, mixed> $requires list form or object form
     */
    public static function constraintFor(array $requires, string $module): ?string
    {
        foreach (self::parseRequires($requires) as $name => $constraint) {
            if (self::sameModule($name, $module)) {
                return $constraint;
            }
        }

        return null;
    }

    /**
     * True when two module names name the same module (case-insensitive, like nwidart's module lookup).
     */
    public static function sameModule(string $a, string $b): bool
    {
        return strcasecmp($a, $b) === 0;
    }
}
