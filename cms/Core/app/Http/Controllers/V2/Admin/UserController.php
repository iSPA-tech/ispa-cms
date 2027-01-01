<?php
/*
 * Copyright (c) 2025 iSPA Team - team@ispa.io.
 * SPDX-License-Identifier: AGPL-3.0-only
 * This file is part of iSPA CMS, free software under the GNU Affero General Public License v3.0 only.
 * See the LICENSE file in the project root. This program comes with ABSOLUTELY NO WARRANTY.
 */

namespace Cms\Core\Http\Controllers\V2\Admin;

use Cms\Core\Responses\AppResponse;

use Exception;
use JsonException;
use App\Constants\Tables;
use App\Constants\UserType;
use App\Enums\UserStatusEnum;
use App\Models\User;
use Cms\Core\Models\Role;
use Cms\Core\Models\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Hash;
use Cms\Core\Traits\Controllers\SearchTrait;
use Cms\Core\Http\Controllers\AdminController;
use Cms\Core\Interfaces\UserInterface;
use Cms\Core\Interfaces\MetaClassInterface;
use Cms\Core\Http\Resources\Meta\MetaClassCollection;
use Cms\Core\Services\MetaAssignmentService;
use Cms\Core\Http\Resources\User\UserCollection;
use Cms\Core\Http\Resources\User\UserDetailResource;
use Cms\Core\Http\Resources\User\UserEditResource;
use Cms\Core\Notifications\QueuedVerifyEmail;
use Cms\Core\Services\UserAccountSettingsService;
use Cms\Core\Events\AuditLogEvent;
use Cms\Core\Events\PasswordChangeNotification;
use Cms\Core\Events\SendEmailPasswordAutoResetEvent;
use Cms\Core\Http\Requests\User\StoreUserRequest;
use Cms\Core\Http\Requests\User\UpdateUserRequest;
use Cms\Core\Http\Requests\User\SetPasswordRequest;
use Cms\Core\Http\Requests\User\PutSaveSettingRequest;
use Cms\Core\Http\Requests\User\MultiDeleteUserRequest;
use Cms\Core\Http\Requests\User\UsersTagAttachRequest;
use Cms\Core\Services\UserTagService;
use Cms\Core\Services\Security\AccountAdministration;
use Cms\Core\Services\Security\AccountAdministrationRefusal;
use Cms\Core\Services\Security\TokenRevoker;

/**
 * Manage users for Admin v2: search, list, create/update with role
 * assignment and meta, set/reset passwords, persist user-specific
 * settings, and delete single or multiple users with policy checks.
 *
 * @see UserAccountSettingsService
 * @package Cms\Core\Http\Controllers\V2\Admin
 * @author  malayvuong
 *
 * @since   1.0.0  (2022-01-17)
 * @last_updated 8.0.0 - 2025-09-09, 00:00 (+07:00)
 */
class UserController extends AdminController
{
    use SearchTrait;

    /**
     * Controller constructor
     *
     * @param UserInterface $model
     * @param UserAccountSettingsService $accountSettings
     *
     * @author malayvuong
     * @since 1.0.0
     */
    public function __construct(
        protected UserInterface $model,
        protected UserAccountSettingsService $accountSettings,
        protected AccountAdministration $administration,
    )
    {
        parent::__construct();
    }

    /**
     * Provide aggregate stats for the admin user dashboard.
     * @return mixed
     */
    public function dashboard(): mixed
    {
        if (!auth()->user()?->can('viewAny', $this->model->model())) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        $shouldReload = filter_var(request()->query('reload'), FILTER_VALIDATE_BOOLEAN);

        if ($shouldReload) {
            cache()->forget('core.user.dashboard');
        }

        $dashboard = cache()->remember('core.user.dashboard', 300, function (): array {
            $now = now();
            $startOfMonth = $now->copy()->startOfMonth();

            $totalUsers = User::query()->count();
            $activeUsers = User::query()
                ->where('status', UserStatusEnum::USER_ACTIVE->value)
                ->count();
            $newUsers = User::query()
                ->where('created_at', '>=', $startOfMonth)
                ->count();

            $students = User::query()
                ->whereIn('type', [UserType::CLIENT, UserType::USER])
                ->count();

            $staffs = User::query()
                ->whereIn('type', [UserType::WEBMASTER, UserType::ADMIN])
                ->count();

            $inactiveUsers = max($totalUsers - $activeUsers, 0);

            $roleDistribution = Role::query()
                ->select('id', 'name')
                ->withCount('users')
                ->orderByDesc('users_count')
                ->get()
                ->map(fn(Role $role) => [
                    'id' => $role->id,
                    'name' => $role->name,
                    'total' => (int)($role->users_count ?? 0),
                ])
                ->values();

            $latestUsers = User::query()
                ->select('id', 'uuid', 'name', 'email', 'status', 'type', 'created_at', 'updated_at')
                ->with(['roles:id,name'])
                ->latest('created_at')
                ->limit(5)
                ->get()
                ->map(fn(User $user) => [
                    'id' => $user->id,
                    'uuid' => $user->uuid,
                    'name' => $user->name,
                    'email' => $user->email,
                    'status' => $user->status,
                    'type' => $user->type,
                    'roles' => $user->roles->map(fn(Role $role) => [
                        'id' => $role->id,
                        'name' => $role->name,
                    ])->values(),
                    'created_at' => optional($user->created_at)->toDateTimeString(),
                    'updated_at' => optional($user->updated_at)->toDateTimeString(),
                ])
                ->values();

            return [
                'last_refreshed_at' => $now->toDateTimeString(),
                'stats' => [
                    'total_users' => $totalUsers,
                    'active_users' => $activeUsers,
                    'inactive_users' => $inactiveUsers,
                    'new_users' => $newUsers,
                    'students' => $students,
                    'staffs' => $staffs,
                ],
                'roles' => $roleDistribution,
                'role_distribution' => $roleDistribution,
                'latest_users' => $latestUsers,
            ];
        });

        return ires()->data($dashboard);
    }

    /**
     * Display the specified user detail.
     * @param  string $identity
     * @param  Request $request
     * @return mixed
     */
    public function show(string $identity, Request $request): mixed
    {
        if (empty($identity)) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        $conditions = is_numeric($identity)
            ? ['id' => (int)$identity]
            : ['uuid' => $identity];

        $model = $this->model->findBy($conditions, ['*'], [
            'roles' => static function ($query) {
                $query->select('roles.id', 'roles.name', 'roles.custom')
                    ->with('permissions:id,name,group');
            },
            'settings:id,user_id,setting_key,setting_value',
            'meta',
            'avatar',
            'auditLogs' => static function ($query): void {
                $query->select(
                    'id',
                    'user_id',
                    'target_id',
                    'target_type',
                    'action',
                    'changed',
                    'ip_address',
                    'agent',
                    'url',
                    'options',
                    'created_at'
                )
                    ->with('creator:id,name,email')
                    ->orderByDesc('created_at')
                    ->limit(25);
            },
            'status_enum:id,name,enum_key',
        ]);

        if (!$model) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        if (!user()?->can(str(Tables::USERS)->singular() . '.view')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        return ires()->data(new UserDetailResource($model));
    }

    /**
     * Provide aggregate student counts for the admin dashboard.
     */
    public function dashboardStudent(): mixed
    {
        if (! user()?->can('user.student')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        $cacheKey = 'core.user.dashboard.student';

        if (filter_var(request()->query('reload'), FILTER_VALIDATE_BOOLEAN)) {
            cache()->forget($cacheKey);
        }

        $payload = cache()->remember($cacheKey, 300, static function (): array {
            $students = User::query()->where('type', UserType::CLIENT);

            return [
                'totalStudent' => (clone $students)->count(),
                'totalStudentActive' => (clone $students)
                    ->whereNotNull('email_verified_at')
                    ->where('status', UserStatusEnum::USER_ACTIVE->value)
                    ->count(),
                'totalStudentInactive' => (clone $students)
                    ->whereNull('email_verified_at')
                    ->where('status', UserStatusEnum::USER_ACTIVE->value)
                    ->count(),
            ];
        });

        return ires()->data($payload);
    }

    /**
     * Persist user-specific settings.
     *
     * @param string $uuid User UUID.
     * @param PutSaveSettingRequest $request Validated settings payload.
     *
     * @return mixed
     *
     * @author malayvuong
     * @since 6.62.6 - 2023-01-14, 12:24 ICT
     */
    public function putSettings(string $uuid, PutSaveSettingRequest $request): mixed
    {
        $user = $this->model->findByUuid($uuid);

        if (!$user) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        if (!user()?->can('user.update') || !$this->administration->mayAdminister(user(), $user)) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        $this->accountSettings->update($user, $request->validated());

        return ires()->message(__('mgs.ok.update', ['name' => __('nav.a.users')]));
    }

    /**
     * Retrieve stored settings for the given user.
     *
     * @param string $uuid User UUID.
     *
     * @return mixed
     *
     * @author vuongnm
     * @since 6.62.6 - 2023-01-09, 10:48 ICT
     */
    public function getSettings(string $uuid): mixed
    {
        $user = $this->model->findByUuid($uuid);

        if (!$user) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        if (!user()?->can('user.update')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        return ires()->data($this->accountSettings->forUser($user));
    }

    /**
     * Queue a fresh email verification notification for an unverified user.
     */
    public function resendEmailVerification(string $uuid): mixed
    {
        if (empty($uuid)) {
            return ires()->error()->message(__('mgs.id.404'));
        }

        $model = $this->model->findBy(['uuid' => $uuid]);

        if (!$model) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        if (!user()?->can('user.update') || !$this->administration->mayAdminister(user(), $model)) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        if ($model->hasVerifiedEmail()) {
            return ires()->error()->message(__('mgs.auth.email-already-verified'));
        }

        $model->notify(new QueuedVerifyEmail());

        return ires()->message(__('mgs.ok.email-verification-queued'));
    }

    /**
     * Set or reset a user's password.
     *
     * @param string $uuid User UUID.
     * @param SetPasswordRequest $request Validated password payload.
     *
     * @return mixed
     *
     * @author malayvuong
     * @since 1.0.0 - 2022-01-17, 13:52
     */
    public function setPassword(string $uuid, SetPasswordRequest $request): mixed
    {
        if (empty($uuid)) {
            return ires()->error()->message(__('mgs.id.404'));
        }

        $model = $this->model->findBy(['uuid' => $uuid]);

        if (!$model) {
            return ires()->error()->message(__('mgs.model.404'));
        }
        //  Check permission & user level
        if (user('id', 0) === $model->id || !user()?->can('user.password') || !$this->administration->mayAdminister(user(), $model)) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        $isAutoPassword = (bool) $request->input('auto_password', false);
        $autoPasswordData = null;

        DB::beginTransaction();

        try {
            if ($isAutoPassword) {
                //  Prepare data for send mail
                $autoPasswordData = [
                    // A random password that meets the site's staff password rule
                    'password' => app(\Cms\Core\Services\Security\SignInSecuritySettings::class)->generatePassword(),
                    'email' => $model->email,
                    'name' => $model->name,
                    'subject' => __('text.auto-pws'),
                    'user_id' => $model->id,
                ];
                //  Process to change password
                $model->password = Hash::make($autoPasswordData['password']);
            } else {
                $model->password = Hash::make(request('password'));
            }

            $model->save();

            DB::commit();
        } catch (Exception $e) {
            DB::rollBack();
            Log::debug($e->getMessage());

            return ires()->error()->message('error');
        }

        // A password set by an operator ends every API token of that account
        app(TokenRevoker::class)->revokeForUser($model, null);

        //  Dispatch events after successful commit to avoid race conditions
        if ($isAutoPassword && $autoPasswordData) {
            event(new SendEmailPasswordAutoResetEvent($autoPasswordData));
        } else {
            event(new PasswordChangeNotification($request->userAgent(), $request->ip(), $model));
        }

        event(new AuditLogEvent('setPassword', [], User::class, auth()->id(), 'fa fa-lock', 'text-yellow-600'));

        return ires()->message('true');
    }

    /**
     * Display a paginated list of users.
     *
     * @return mixed
     * @author malayvuong
     */
    public function index(): mixed
    {
        if (!auth()->user()?->can('viewAny', $this->model->model())) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        $model = $this->model->get([
            'where' => [
                ['level', '>=', user()->level],
            ],
            'latest' => true,
            'page' => request('pageSize', 10),
            'filter' => request()->all(),
            'with' => [
                'roles:id,name,custom',
            ],
        ]);

        return ires()->data(new UserCollection($model));
    }

    /** `GET users/filter`: paged users for the tag/role filtered Users list (`{items, total, page, per_page}`); needs `user.viewAny`, keeps the level rule of index(). */
    public function filter(Request $request, UserTagService $tags): mixed
    {
        abort_unless($request->user()?->can('user.viewAny'), 403);
        $filter = $request->validate(UserTagService::filterRules()) + ['min_level' => (int) user('level', 99)];
        $filter['types'] ??= UserTagService::ALL_TYPES;
        $filter['status'] ??= 'all';
        $page = $tags->paginateFiltered($filter);

        return ires()->data([
            'items' => collect($page->items())->map(fn (User $u): array => $tags->presentRow($u) + [
                'id' => $u->id, 'username' => $u->username, 'mobile' => $u->mobile, 'status' => $u->status, 'level' => $u->level,
                'emailVerifiedAt' => $u->email_verified_at?->toIso8601String(), 'isDeleted' => false,
            ])->values(),
            'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ]);
    }

    /**
     * The extra-information fields (meta classes of target "User") that the user create and edit forms draw.
     *
     * Whoever may create or edit a user may read them: the form cannot be filled in without them. The target is fixed
     * here and the answer is read-only, so this opens nothing of the Meta Class settings (other targets, create,
     * update and delete keep their `meta_class.*` keys).
     */
    public function formMeta(MetaClassInterface $metaClasses): mixed
    {
        if (!user()?->can('user.create') && !user()?->can('user.update')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        return ires()->data(new MetaClassCollection($metaClasses->get([
            'where' => ['type' => 'class', 'target' => 'User'],
            'with' => [
                'group.options' => fn($query) => $query->orderBy('is_required', 'desc'),
                'options' => fn($query) => $query->orderBy('is_required', 'desc'),
            ],
            'page' => 100,
        ])));
    }

    /** `POST users/tags/attach`: attach tags (source `manual`) to the given users or to every user a filter matches; answers `{affected}`. */
    public function attachTags(UsersTagAttachRequest $request, UserTagService $tags): mixed
    {
        return $this->applyTags($request, $tags, true);
    }

    /** `POST users/tags/detach`: detach tags from the given users or from every user a filter matches; answers `{affected}`. */
    public function detachTags(UsersTagAttachRequest $request, UserTagService $tags): mixed
    {
        return $this->applyTags($request, $tags, false);
    }

    /**
     * Shared body of attachTags/detachTags: explicit uuids (any status or type) or a server-side filter run with the 5,000 cap.
     *
     * An account of a stronger level is left out by the levels of the roles. A filter run also keeps the stored level the
     * list shows accounts by, so it never reaches rows the person did not see.
     */
    private function applyTags(UsersTagAttachRequest $request, UserTagService $tags, bool $attach): mixed
    {
        $data = $request->validated();
        $tagIds = $tags->tagIdsFor($data['tag_uuids']);
        $scope = ['status' => 'all', 'types' => UserTagService::ALL_TYPES];
        $actor = $request->user();
        $mayTag = fn (User $target): bool => $this->administration->mayAdminister($actor, $target);
        if (!empty($data['user_uuids'])) {
            $ids = $tags->filteredUsersQuery(['uuids' => $data['user_uuids']] + $scope)->with('roles')->get()->filter($mayTag)->pluck('id')->all();
            $affected = $attach ? $tags->attach($ids, $tagIds, UserTagService::SOURCE_MANUAL) : $tags->detach($ids, $tagIds);
        } else {
            $filter = $data['filter'] + $scope + ['min_level' => (int) user('level', 99)]; // a status or types sent by the client wins over the defaults
            $affected = $attach ? $tags->attachToFilter($filter, $tagIds, UserTagService::SOURCE_MANUAL, $mayTag) : $tags->detachFromFilter($filter, $tagIds, $mayTag);
        }

        return ires()->data(['affected' => $affected]);
    }

    /**
     * Store a newly created user.
     *
     * @param StoreUserRequest $request Validated request payload.
     *
     * @return mixed
     * @author malayvuong
     */
    public function store(StoreUserRequest $request): mixed
    {
        $model = $this->fill();
        $actor = auth()->user();

        //  A user cannot exist without a role, so creating one needs the key that gives roles as well
        if (!$actor?->can('create', $model) || !$actor->can('user.role')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        try {
            $this->administration->transaction(function () use ($model, $actor): void {
                $actor = $this->administration->current($actor);

                if ($this->refusesRoleChange($model, $actor) || $this->refusesNewType($model, $actor)) {
                    throw new AccountAdministrationRefusal();
                }

                $model->save();

                //  Call to Update info
                $this->updateInfo($model);

                //  Update level
                $model->level = $model->unsetRelation('roles')->roleLevel();
                $model->save();
            });
        } catch (AccountAdministrationRefusal $e) {
            return ires()->error()->message($e->sentence());
        } catch (Exception $e) {
            Log::debug($e);

            return ires()->error()->message(__('mgs.er.create', ['name' => __('nav.a.users')]));
        }

        return ires()->message(__('mgs.ok.create', ['name' => __('nav.a.users')]));
    }

    /**
     * Hydrate the User model with request data.
     *
     * @param mixed|null $model Existing model or null to instantiate a new one.
     *
     * @return mixed Populated model instance.
     *
     * @author malayvuong
     * @since  1.0.0
     * @last_updated 8.0.0 - 2025-09-06, 11:00 (+07:00)
     */
    protected function fill(mixed $model = null): mixed
    {
        if (!$model) {
            $model = $this->model->model();
        }

        $model->fill(request()->only($model->getFillable()));

        if ($model->id > 0) {
            unset($model->password);
        } else {
            /** Set uuid string */
            $model->uuid = $this->model->checkUnique('uuid', str()->uuid());
            //  Set password
            $model->password = Hash::make(request('password'));
        }

        return $model;
    }

    /**
     * True when the request would change the roles of the account and the actor must not make that change.
     *
     * Roles are given and taken only with `user.role`, the key the user forms hide the roles field behind; without it
     * a request may repeat the roles the account already holds (a form that keeps them in its state) and nothing
     * else. With it, `AccountAdministration` still refuses a change of one's own roles and a role of a stronger
     * level than the actor's.
     *
     * @param mixed $model The account as stored (not yet filled from the request), or a new model.
     * @param User $actor The signed-in account, read inside the transaction.
     */
    protected function refusesRoleChange(mixed $model, User $actor): bool
    {
        if (!request()->has('roles')) {
            return false;
        }

        $wanted = $this->administration->ids((array) request('roles'));
        $current = $model->exists ? $this->administration->ids($model->roles()->pluck('roles.id')->all()) : [];

        if ($wanted === $current) {
            return false;
        }

        return !$actor->can('user.role')
            || $this->administration->refusesRoles($actor, $model->exists ? $model : null, $wanted);
    }

    /**
     * True when the request would change the account type of an existing user and the actor must not make that
     * change: the type is changed only with `user.type`, the key the forms hide that field behind, and never on one's
     * own account. Called before the request is filled into the model.
     *
     * @param mixed $model The account as stored.
     * @param User $actor The signed-in account, read inside the transaction.
     */
    protected function refusesTypeChange(mixed $model, User $actor): bool
    {
        $type = $this->requestedType();

        if ($type === null || $type === (int) $model->type) {
            return false;
        }

        return !$actor->can('user.type') || $this->administration->refusesType($actor, $model, $type);
    }

    /**
     * Set the account type of a new user, and tell whether the actor must not choose the one the request asks for.
     *
     * Without a type in the request the user gets `AccountAdministration::DEFAULT_TYPE`, which may not open the
     * admin. Any other type needs `user.type`.
     *
     * @param mixed $model The new model, already filled from the request.
     * @param User $actor The signed-in account, read inside the transaction.
     */
    protected function refusesNewType(mixed $model, User $actor): bool
    {
        $type = $this->requestedType() ?? AccountAdministration::DEFAULT_TYPE;
        $model->type = $type;

        if ($type === AccountAdministration::DEFAULT_TYPE) {
            return false;
        }

        return !$actor->can('user.type') || $this->administration->refusesType($actor, null, $type);
    }

    /**
     * Account type the request asks for: null when it names none, -1 when the value is not a whole number (which no
     * type equals, so it is refused instead of being read as type 0).
     */
    private function requestedType(): ?int
    {
        if (!request()->has('type') || request('type') === null || request('type') === '') {
            return null;
        }

        $type = request('type');

        return is_int($type) || (is_string($type) && preg_match('/^\d{1,3}$/', $type) === 1) ? (int) $type : -1;
    }

    /**
     * Update user information and related metadata.
     *
     * @param mixed $model User model being updated.
     *
     * @return void
     *
     * @throws JsonException
     *
     * @since 1.0.0
     * @author malayvuong
     */
    protected function updateInfo(mixed $model): void
    {
        app(MetaAssignmentService::class)->syncNamed($model, (array)request('meta'));
        $this->syncAvatar($model);

        // An empty list takes every role away; the change was checked by refusesRoleChange()
        if (request()->has('roles')) {
            $model->roles()->sync($this->administration->ids((array) request('roles')));
        }
    }

    /**
     * Show the form for editing the specified user.
     *
     * @param string $uuid User UUID.
     *
     * @return mixed
     *
     * @author malayvuong
     */
    public function edit(string $uuid): mixed
    {
        if (empty($uuid)) {
            return ires()->error()->message(__('mgs.id.404'));
        }

        $model = $this->model->findBy(['uuid' => $uuid], ['*'], [
            'roles:id,name,custom',
            'meta',
            'avatar',
        ]);

        if (!$model) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        if (!user()?->can(str(Tables::USERS)->singular() . '.update')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        return ires()->data(new UserEditResource($model));
    }

    /**
     * Update the specified user in storage.
     *
     * @param string $uuid User UUID.
     * @param UpdateUserRequest $request Validated request payload.
     *
     * @return mixed
     *
     * @author malayvuong
     */
    public function update(string $uuid, UpdateUserRequest $request): mixed
    {
        if (empty($uuid)) {
            return ires()->error()->message(__('mgs.id.404'));
        }

        $model = $this->model->findBy(['uuid' => $uuid]);

        if (!$model) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        $actor = user();

        if (!$actor?->can(str(Tables::USERS)->singular() . '.update')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        try {
            $this->administration->transaction(function () use ($model, $actor): void {
                $actor = $this->administration->current($actor);
                $model->refresh();

                if (!$this->administration->mayAdminister($actor, $model)
                    || $this->refusesRoleChange($model, $actor)
                    || $this->refusesTypeChange($model, $actor)) {
                    throw new AccountAdministrationRefusal();
                }

                $this->fill($model);

                //  Call to Update info
                $this->updateInfo($model);

                //  Update level
                $model->level = $model->unsetRelation('roles')->roleLevel();

                $model->save();
            });
        } catch (AccountAdministrationRefusal $e) {
            return ires()->error()->message($e->sentence());
        } catch (Exception $e) {
            Log::debug($e->getMessage(), [$e->getTraceAsString()]);

            return ires()->error()->message(__('mgs.er.update', ['name' => __('nav.a.users')]));
        }

        return ires()->message(__('mgs.ok.update', ['name' => __('nav.a.users')]));
    }

    /**
     * Remove the specified user from storage.
     *
     * @param string $uuid User UUID.
     *
     * @return mixed
     *
     * @author malayvuong
     */
    public function destroy(string $uuid): mixed
    {
        if (empty($uuid)) {
            return ires()->error()->message(__('mgs.id.404'));
        }

        $model = $this->model->findBy(['uuid' => $uuid]);

        if (!$model) {
            return ires()->error()->message(__('mgs.model.404'));
        }

        $actor = user();

        if (!$actor || $model->id === 1 || $actor->id === $model->id || !$actor->can('user.delete')) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        try {
            $this->administration->transaction(function () use ($model, $actor): void {
                $model->refresh();

                if (!$this->administration->mayAdminister($this->administration->current($actor), $model)) {
                    throw new AccountAdministrationRefusal();
                }

                if (!$model->delete()) {
                    throw new Exception('The user could not be deleted.');
                }
            });
        } catch (AccountAdministrationRefusal $e) {
            return ires()->error()->message($e->sentence());
        } catch (Exception $e) {
            Log::debug($e->getMessage());

            return ires()->error()->message(__('mgs.er.delete', ['name' => __('nav.a.users')]));
        }

        return ires()->message(__('mgs.ok.delete', ['name' => __('nav.a.users')]));
    }

    protected function syncAvatar(User $model): void
    {
        if (!request()->exists('avatar')) {
            return;
        }

        Upload::query()
            ->where('target_type', User::class)
            ->where('target_id', $model->id)
            ->where('category', 'avatar')
            ->update([
                'target_type' => null,
                'target_id' => null,
                'category' => null,
                'main' => false,
            ]);

        $avatarId = collect(request('avatar', []))
            ->filter(static fn($item) => is_array($item) && !empty($item['id']))
            ->pluck('id')
            ->first();

        if (!$avatarId) {
            return;
        }

        Upload::query()
            ->whereKey($avatarId)
            ->update([
                'target_type' => User::class,
                'target_id' => $model->id,
                'category' => 'avatar',
                'type' => 'avatar',
                'main' => true,
            ]);
    }

    /**
     * Remove multiple users from storage.
     *
     * @param MultiDeleteUserRequest $request Validated deletion request.
     *
     * @return mixed
     *
     * @author malayvuong
     */
    public function massDestroy(MultiDeleteUserRequest $request): mixed
    {
        if (!user()?->can('delete', $this->model->model())) {
            return ires()->error()->message(__('mgs.no.permission'));
        }

        return ires()->message(__('mgs.ok.delete', ['name' => __('nav.a.users')]));
    }
}
