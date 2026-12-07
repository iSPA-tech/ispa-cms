<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Http\Requests\User;

use Cms\Core\Http\RedirectFailedTrait;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * Validates input for creation of a user.
 *
 * Rules: Requires name (max 255), unique username and email; handles password and role assignment.
 *
 * @package Cms\Core\Http\Requests\User
 * @author  iSPA Team
 * @since   8.0.0 (2026-03-17)
 */
class StoreUserRequest extends FormRequest
{
    use RedirectFailedTrait;

    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules(): array
    {
        return [
            'name' => 'string|required|max:255',
            'username' => 'alpha_dash|required|max:100|unique:users,username',
            'email' => 'email|required|max:255|unique:users,email',
            // Staff password rule of the site (Settings > Sign-in security)
            'password' => ['string', 'required', Password::defaults()],
            'roles' => 'array|required|min:1',
            'roles.*' => 'integer|exists:roles,id',
            'status' => 'required|exists:enumerates,enum_key',
            'avatar' => 'nullable|array|max:1',
            'avatar.*.id' => 'required|integer|exists:uploads,id',
        ];
    }
}
