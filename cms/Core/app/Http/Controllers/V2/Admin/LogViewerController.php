<?php
/*
 * Copyright (c) 2026 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

declare(strict_types=1);

namespace Cms\Core\Http\Controllers\V2\Admin;

use App\Models\User;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Services\Logs\LogFileReader;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Webmaster-only log viewer (Settings > System logs): the list of the application's log files and a masked, bounded
 * tail of one of them. Access is enforced by the `admin.webmaster` route middleware.
 *
 * Read-only: nothing is deleted and no raw file is served. The browser sends a file name from the list, never a path;
 * what may be read, how much and how it is masked is decided by {@see LogFileReader}. Every read is written to the
 * audit trail (`system.log.viewed`: file and byte range, not the search text).
 *
 * @package Cms\Core\Http\Controllers\V2\Admin
 */
class LogViewerController extends AdminController
{
    /**
     * @param LogFileReader $reader Lists and reads the log files.
     */
    public function __construct(private readonly LogFileReader $reader)
    {
        parent::__construct();
    }

    /**
     * List the readable log files with the filter levels and the read limits.
     *
     * @return mixed Admin API response.
     */
    public function index(): mixed
    {
        return ires()->data([
            'files' => $this->reader->files(),
            'levels' => LogFileReader::LEVELS,
            'limits' => ['bytes' => LogFileReader::MAX_BYTES, 'lines' => LogFileReader::MAX_LINES],
        ]);
    }

    /**
     * Read one window of a listed file: the end of the file, or the window before the byte offset `before`.
     *
     * @param Request $request `file` (a listed name), optional `before`, `level`, `search`.
     * @return mixed Admin API response; 404 `LOG_FILE_NOT_FOUND` for any name that is not a listed file.
     */
    public function show(Request $request): mixed
    {
        $data = $request->validate([
            'file' => ['required', 'string', 'max:255'],
            'before' => ['nullable', 'integer', 'min:0'],
            'level' => ['nullable', 'string', Rule::in(LogFileReader::LEVELS)],
            'search' => ['nullable', 'string', 'max:' . LogFileReader::MAX_SEARCH_CHARS],
        ]);

        $window = $this->reader->read(
            $data['file'],
            isset($data['before']) ? (int) $data['before'] : null,
            $data['level'] ?? null,
            $data['search'] ?? null,
        );
        if ($window === null) {
            // One answer for a missing file, a path, a link out of the folder and a file that is not a log.
            return ires()->error()->code(404)->errorCode('LOG_FILE_NOT_FOUND')->message('This log file is not in the list.');
        }

        event(new AuditLogEvent(
            'system.log.viewed',
            ['file' => $window['file']['name'], 'from' => $window['from'], 'to' => $window['to']],
            User::class,
            (int) $request->user()->id,
            'fa fa-file-text-o',
            'info',
        ));

        return ires()->data($window);
    }
}
