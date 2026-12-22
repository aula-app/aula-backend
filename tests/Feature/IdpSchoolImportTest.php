<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Jobs\ImportSchoolForTenant;
use App\Models\LegacyUser;
use App\Models\Tenant;
use App\Services\Idp\RoomEnrolment;
use App\Services\Idp\SchoolImport;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTestTenant;
use Tests\Concerns\SeedsStandardRoom;
use Tests\TestCase;

/**
 * Covers SchoolImport: an IdpGroup becomes an `au_rooms` row and an IdpUser
 * becomes a LegacyUser enrolled in those rooms with a per-room role.
 */
class IdpSchoolImportTest extends TestCase
{
    use CreatesTestTenant;
    use SeedsStandardRoom;

    private const string API_URL = 'https://api.eduplaces.test';

    private const string AUTH_URL = 'https://auth.eduplaces.test';

    private const string SCHOOL = 'school-import-test';

    /** @var list<array<string, mixed>> */
    private array $idmGroups = [];

    /** @var list<array<string, mixed>> */
    private array $idmPeople = [];

    private bool $idmBroken = false;

    private bool $peopleForbidden = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensureTestTenantExists();
        // Shared across test classes, so the in-memory copy goes stale and
        // Eloquent would skip writes it wrongly believes are no-ops.
        self::$testTenant->refresh();
        self::$testTenant->update(['idp_school_id' => self::SCHOOL, 'sso_provider' => 'eduplaces']);

        config([
            'idp.providers.eduplaces.auth_url' => self::AUTH_URL,
            'idp.providers.eduplaces.api_url' => self::API_URL,
            'idp.providers.eduplaces.client_id' => 'test-client',
            'idp.providers.eduplaces.client_secret' => 'test-secret',
            'idp.providers.eduplaces.roles' => ['TEACHER' => 40, 'STUDENT' => 20],
            'idp.providers.eduplaces.default_role' => 20,
        ]);

        Cache::flush();
        $this->cleanTenant();

        $this->idmGroups = [];
        $this->idmPeople = [];
        $this->idmBroken = false;
        $this->peopleForbidden = false;
        $this->fakeIdm();
    }

    protected function tearDown(): void
    {
        $this->cleanTenant();
        Tenant::where('id', self::$testTenant->id)->update([
            'idp_school_id' => null,
            'idp_import_status' => null,
            'idp_migration_status' => null,
        ]);
        parent::tearDown();
    }

    public function test_imports_groups_as_rooms_and_people_as_users(): void
    {
        $this->seedSchool();

        $this->import();

        self::$testTenant->run(function () {
            $rooms = DB::table('au_rooms')->whereNotNull('idp_group_id')->get();
            $users = LegacyUser::whereNotNull('idp_user_id')->get();

            $this->assertCount(2, $rooms, 'each Eduplaces group should become a room');
            $this->assertSame(['Klasse 5a', 'Klasse 5b'], $rooms->pluck('room_name')->sort()->values()->all());
            $this->assertCount(3, $users);
            // au_groups plays no part in the integration.
            $this->assertSame(0, DB::table('au_groups')->count());
        });
    }

    public function test_enrols_users_into_their_rooms_with_a_role(): void
    {
        $this->seedSchool();

        $this->import();

        self::$testTenant->run(function () {
            $room = DB::table('au_rooms')->where('idp_group_id', 'group-5a')->first();
            $teacher = LegacyUser::where('idp_user_id', 'person-teacher')->firstOrFail();
            $student = LegacyUser::where('idp_user_id', 'person-student')->firstOrFail();

            $this->assertSame(1, DB::table('au_rel_rooms_users')
                ->where('room_id', $room->id)->where('user_id', $teacher->id)->count());
            $this->assertSame(1, DB::table('au_rel_rooms_users')
                ->where('room_id', $room->id)->where('user_id', $student->id)->count());

            // The per-room role in the `roles` column, not the membership row
            // alone.
            $this->assertSame(40, $this->roleFor($teacher, (string) $room->hash_id));
            $this->assertSame(20, $this->roleFor($student, (string) $room->hash_id));
        });
    }

    public function test_takes_real_names_from_the_user_listing(): void
    {
        $this->seedSchool();

        $this->import();

        self::$testTenant->run(function () {
            $teacher = LegacyUser::where('idp_user_id', 'person-teacher')->firstOrFail();

            $this->assertSame('Stephanie Schuster', $teacher->displayname);
            $this->assertSame('Stephanie Schuster', $teacher->realname);
            $this->assertStringStartsWith('stephanie.schuster', (string) $teacher->username);
        });
    }

    public function test_falls_back_to_the_pseudonym_when_no_real_name_is_exposed(): void
    {
        // What `/people` returns to an app with pseudonymous entitlements: a
        // pseudonym and no name.
        $this->idmGroups = [];
        $this->idmPeople = [[
            'id' => 'person-pseudo',
            'role' => 'STUDENT',
            'pseudonym' => 'Denk Raumfahrer',
            'groups' => [],
        ]];

        $this->import();

        self::$testTenant->run(function () {
            $user = LegacyUser::where('idp_user_id', 'person-pseudo')->firstOrFail();

            $this->assertSame('Denk Raumfahrer', $user->displayname);
            // A pseudonym is not a legal name and must not reach `realname`.
            $this->assertNull($user->realname);
            $this->assertStringStartsWith('denk.raumfahrer', (string) $user->username);
        });
    }

    public function test_maps_roles_onto_userlevel(): void
    {
        $this->seedSchool();

        $this->import();

        self::$testTenant->run(function () {
            $this->assertSame(40, LegacyUser::where('idp_user_id', 'person-teacher')->firstOrFail()->userlevel->value);
            $this->assertSame(20, LegacyUser::where('idp_user_id', 'person-student')->firstOrFail()->userlevel->value);
        });
    }

    public function test_imported_users_have_no_email(): void
    {
        $this->seedSchool();

        $this->import();

        self::$testTenant->run(function () {
            // The directory exposes no address, so idp_user_id is the only
            // identifier the import has.
            $this->assertSame(0, LegacyUser::whereNotNull('idp_user_id')->whereNotNull('email')->count());
            $this->assertSame(3, LegacyUser::whereNotNull('idp_user_id')->count());
        });
    }

    public function test_records_progress_on_the_tenant(): void
    {
        $this->seedSchool();

        $this->import();

        $tenant = self::$testTenant->fresh();

        $this->assertSame(SchoolImport::STATUS_COMPLETED, $tenant->idp_import_status);
        $this->assertSame(2, (int) $tenant->idp_import_rooms);
        $this->assertSame(3, (int) $tenant->idp_import_users);
        $this->assertNotNull($tenant->idp_import_finished_at);
        $this->assertNull($tenant->idp_import_error);
    }

    public function test_a_migrating_school_moves_on_when_the_import_lands(): void
    {
        $this->seedSchool();
        Tenant::where('id', self::$testTenant->id)
            ->update(['idp_migration_status' => Tenant::IDP_MIGRATION_IMPORTING]);

        $this->runImportJob();

        // Without this the tenant stays on IDP_MIGRATION_IMPORTING after the
        // import has completed.
        $this->assertSame(Tenant::IDP_MIGRATION_LINKING, self::$testTenant->fresh()->idp_migration_status);
    }

    public function test_a_greenfield_school_has_no_migration_state_to_advance(): void
    {
        $this->seedSchool();

        $this->runImportJob();

        $tenant = self::$testTenant->fresh();
        $this->assertNull($tenant->idp_migration_status);
        $this->assertSame(SchoolImport::STATUS_COMPLETED, $tenant->idp_import_status);
    }

    public function test_enrolment_survives_the_membership_appearing_after_it_was_read(): void
    {
        self::$testTenant->run(function () {
            $room = $this->app->make(RoomEnrolment::class)->upsertRoom('group-race', 'Klasse Race');
            $user = new LegacyUser;
            $user->idp_user_id = 'person-race';
            $user->username = 'import.race';
            $user->hash_id = md5('person-race');
            $user->displayname = 'Race';
            $user->save();

            // A second writer wins between the read and the write.
            $injected = false;
            $writes = [];
            DB::connection()->listen(function ($query) use (&$injected, &$writes, $room, $user) {
                if (str_starts_with($query->sql, 'insert into `au_rel_rooms_users`')) {
                    $writes[] = $query->sql;
                }

                if ($injected || ! str_starts_with($query->sql, 'select `status` from `au_rel_rooms_users`')) {
                    return;
                }

                $injected = true;
                DB::table('au_rel_rooms_users')->insert([
                    'room_id' => $room['id'], 'user_id' => $user->id, 'status' => 3, 'updater_id' => 0,
                ]);
                $writes = [];
            });

            $this->app->make(RoomEnrolment::class)->enrol($user->id, $room['id'], $room['hash_id'], 20);

            $this->assertTrue($injected);
            $this->assertCount(1, $writes);
            $this->assertStringContainsString('on duplicate key update', $writes[0]);
            $this->assertSame(1, (int) DB::table('au_rel_rooms_users')
                ->where('room_id', $room['id'])->where('user_id', $user->id)->value('status'));
        });
    }

    public function test_a_second_delivery_does_not_run_beside_an_import_in_progress(): void
    {
        $this->seedSchool();
        Tenant::where('id', self::$testTenant->id)->update(['idp_import_status' => SchoolImport::STATUS_PENDING]);

        $job = new ImportSchoolForTenant(self::$testTenant->id);
        $overlap = $job->middleware()[0];
        $this->assertInstanceOf(WithoutOverlapping::class, $overlap);

        $running = Cache::lock($overlap->getLockKey($job), 60);
        $this->assertTrue($running->get());

        try {
            ImportSchoolForTenant::dispatch(self::$testTenant->id);

            $this->assertSame(SchoolImport::STATUS_PENDING, self::$testTenant->fresh()->idp_import_status);
        } finally {
            $running->release();
        }

        ImportSchoolForTenant::dispatch(self::$testTenant->id);

        $this->assertSame(SchoolImport::STATUS_COMPLETED, self::$testTenant->fresh()->idp_import_status);
    }

    public function test_the_queue_does_not_redeliver_an_import_that_is_still_inside_its_timeout(): void
    {
        $job = new ImportSchoolForTenant(self::$testTenant->id);

        $this->assertGreaterThan(0, $job->timeout);
        $this->assertGreaterThan($job->timeout, config('queue.connections.database.retry_after'));
        // A killed worker cannot release its lock, so it has to lapse before the retry.
        $this->assertGreaterThan($job->timeout, $job->middleware()[0]->expiresAfter);
        $this->assertLessThan(config('queue.connections.database.retry_after'), $job->middleware()[0]->expiresAfter);
    }

    public function test_a_migration_whose_import_gave_up_goes_back_to_the_review(): void
    {
        Tenant::where('id', self::$testTenant->id)
            ->update(['idp_migration_status' => Tenant::IDP_MIGRATION_IMPORTING]);

        (new ImportSchoolForTenant(self::$testTenant->id))->failed(new \RuntimeException('worker died'));

        // Back to IDP_MIGRATION_REVIEWING, where an admin can revisit the
        // proposal and retry.
        $tenant = self::$testTenant->fresh();
        $this->assertSame(Tenant::IDP_MIGRATION_REVIEWING, $tenant->idp_migration_status);
        $this->assertSame(SchoolImport::STATUS_FAILED, $tenant->idp_import_status);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->seedSchool();

        $this->import();
        $this->import();

        self::$testTenant->run(function () {
            $this->assertSame(2, DB::table('au_rooms')->whereNotNull('idp_group_id')->count());
            $this->assertSame(3, LegacyUser::whereNotNull('idp_user_id')->count());

            $teacher = LegacyUser::where('idp_user_id', 'person-teacher')->firstOrFail();
            $roles = json_decode((string) $teacher->roles, true);
            $rooms = array_column($roles, 'room');
            $this->assertSame($rooms, array_unique($rooms), 'roles must not accumulate duplicate room entries');
        });
    }

    public function test_a_group_named_like_the_standard_room_becomes_its_own_room(): void
    {
        $standard = $this->standardRoom();
        $this->idmGroups = [
            ['id' => 'group-school', 'name' => mb_strtoupper($standard['name'])],
            ['id' => 'group-5a', 'name' => 'Klasse 5a'],
        ];

        $this->import();
        // A second run must not rename the room back.
        $this->import();

        self::$testTenant->run(function () use ($standard) {
            $main = DB::table('au_rooms')->where('id', $standard['id'])->first();

            $this->assertNull($main->idp_group_id);
            $this->assertSame($standard['name'], $main->room_name);
            $this->assertSame(1, (int) $main->type);

            $imported = DB::table('au_rooms')->where('idp_group_id', 'group-school')->get();

            $this->assertCount(1, $imported);
            $this->assertSame(mb_strtoupper($standard['name']).' (Eduplaces)', $imported[0]->room_name);
            $this->assertSame(0, (int) $imported[0]->type);
            $this->assertSame('Klasse 5a', DB::table('au_rooms')->where('idp_group_id', 'group-5a')->value('room_name'));
        });
    }

    public function test_a_standard_room_that_is_already_linked_keeps_its_name(): void
    {
        $standard = $this->standardRoom();
        self::$testTenant->run(fn () => DB::table('au_rooms')
            ->where('id', $standard['id'])->update(['idp_group_id' => 'group-school']));
        $this->idmGroups = [['id' => 'group-school', 'name' => $standard['name']]];

        try {
            $this->import();

            self::$testTenant->run(function () use ($standard) {
                $this->assertSame($standard['name'], DB::table('au_rooms')->where('id', $standard['id'])->value('room_name'));
                $this->assertSame(1, DB::table('au_rooms')->where('idp_group_id', 'group-school')->count());
            });
        } finally {
            // cleanTenant() deletes every linked room, and this one may not be ours.
            self::$testTenant->run(fn () => DB::table('au_rooms')
                ->where('id', $standard['id'])->update(['idp_group_id' => null]));
        }
    }

    public function test_moving_a_student_between_classes_unenrols_them(): void
    {
        $this->seedSchool();
        $this->import();

        // Student moves from 5a to 5b.
        $this->idmPeople = array_map(function (array $p): array {
            if ($p['id'] === 'person-student') {
                $p['groups'] = [['id' => 'group-5b', 'name' => 'Klasse 5b']];
            }

            return $p;
        }, $this->idmPeople);

        $this->import();

        self::$testTenant->run(function () {
            $student = LegacyUser::where('idp_user_id', 'person-student')->firstOrFail();
            $old = DB::table('au_rooms')->where('idp_group_id', 'group-5a')->first();
            $new = DB::table('au_rooms')->where('idp_group_id', 'group-5b')->first();

            $this->assertSame(0, DB::table('au_rel_rooms_users')->where('room_id', $old->id)->where('user_id', $student->id)->count());
            $this->assertSame(1, DB::table('au_rel_rooms_users')->where('room_id', $new->id)->where('user_id', $student->id)->count());
            $this->assertSame(20, $this->roleFor($student, (string) $new->hash_id));
            $this->assertNull($this->roleFor($student, (string) $old->hash_id), 'the old class role must be gone');
        });
    }

    public function test_does_not_demote_an_admin(): void
    {
        $this->seedSchool();

        // The account bootstrapIdpTenant() claimed is a TEACHER to the
        // directory and UserLevel::Admin in aula.
        $adminId = (int) self::$testTenant->run(function () {
            $u = new LegacyUser;
            $u->username = 'import.admin';
            $u->displayname = 'Import Admin';
            $u->idp_user_id = 'person-teacher';
            $u->userlevel = 50;
            $u->status = UserStatus::Active;
            $u->hash_id = md5('import.admin');
            $u->save();

            return $u->id;
        });

        $this->import();

        self::$testTenant->run(function () use ($adminId) {
            $this->assertSame(50, LegacyUser::find($adminId)->userlevel->value);
        });
    }

    public function test_fails_when_people_is_not_granted(): void
    {
        // `/users` alone lists only accounts with access, so importing from it
        // would drop most of the school.
        $this->seedSchool();
        $this->peopleForbidden = true;

        try {
            $this->import();
            $this->fail('the import should have surfaced the refusal');
        } catch (\Throwable) {
            // expected
        }

        $this->assertSame(SchoolImport::STATUS_FAILED, self::$testTenant->fresh()->idp_import_status);

        self::$testTenant->run(function () {
            $this->assertSame(0, LegacyUser::whereNotNull('idp_user_id')->count());
        });
    }

    public function test_marks_the_tenant_failed_when_the_idm_breaks(): void
    {
        // A flag rather than a second Http::fake(): fakes merge, so a new stub
        // for an already-stubbed URL never matches.
        $this->idmBroken = true;

        try {
            $this->import();
            $this->fail('the import should have surfaced the failure');
        } catch (\Throwable) {
            // expected
        }

        $tenant = self::$testTenant->fresh();

        $this->assertSame(SchoolImport::STATUS_FAILED, $tenant->idp_import_status);
        $this->assertNotNull($tenant->idp_import_error);
    }

    // =========================================================
    // Helpers
    // =========================================================

    private function import(): void
    {
        $tenant = self::$testTenant->fresh();

        $tenant->run(fn () => $this->app->make(SchoolImport::class)->run($tenant));
    }

    /**
     * Through ImportSchoolForTenant rather than SchoolImport: advancing
     * idp_migration_status is the job's work, not the service's.
     */
    private function runImportJob(): void
    {
        (new ImportSchoolForTenant(self::$testTenant->id))->handle($this->app->make(SchoolImport::class));
    }

    private function seedSchool(): void
    {
        $this->idmGroups = [
            ['id' => 'group-5a', 'name' => 'Klasse 5a'],
            ['id' => 'group-5b', 'name' => 'Klasse 5b'],
        ];

        $this->idmPeople = [
            [
                'id' => 'person-teacher',
                'role' => 'TEACHER',
                'name' => ['firstFull' => 'Stephanie', 'firstCall' => 'Stephanie', 'last' => 'Schuster'],
                'groups' => [['id' => 'group-5a', 'name' => 'Klasse 5a']],
            ],
            [
                'id' => 'person-student',
                'role' => 'STUDENT',
                'name' => ['firstFull' => 'Wilma Johanna Sophie', 'firstCall' => 'Johanna', 'last' => 'Becker'],
                'groups' => [['id' => 'group-5a', 'name' => 'Klasse 5a']],
            ],
            [
                'id' => 'person-noclass',
                'role' => 'STUDENT',
                'name' => ['firstCall' => 'Ohne', 'last' => 'Klasse'],
                'groups' => [],
            ],
        ];
    }

    private function fakeIdm(): void
    {
        Http::fake(function (Request $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if ($this->idmBroken && ! str_ends_with($path, '/oauth2/token')) {
                return Http::response(status: 503);
            }

            return match (true) {
                str_ends_with($path, '/oauth2/token') => Http::response([
                    'access_token' => 'token', 'token_type' => 'bearer', 'expires_in' => 3599,
                ]),
                (bool) preg_match('#/schools/[^/]+/groups$#', $path) => Http::response(array_map(
                    fn (array $g): array => ['id' => $g['id'], 'name' => $g['name']],
                    $this->idmGroups,
                )),
                (bool) preg_match('#/schools/[^/]+/people$#', $path) => $this->peopleForbidden
                    ? Http::response(status: 403)
                    : Http::response($this->idmPeople),
                (bool) preg_match('#/schools/[^/]+/users$#', $path) => Http::response($this->idmPeople),
                (bool) preg_match('#/people/([^/]+)$#', $path, $m) => $this->personResponse(urldecode($m[1])),
                default => Http::response(status: 404),
            };
        });
    }

    private function personResponse(string $id): PromiseInterface
    {
        foreach ($this->idmPeople as $person) {
            if ($person['id'] === $id) {
                return Http::response($person);
            }
        }

        return Http::response(status: 404);
    }

    /**
     * The `roles` entry for one room, or null when the user has none.
     */
    private function roleFor(LegacyUser $user, string $roomHashId): ?int
    {
        foreach (json_decode((string) $user->roles, true) ?: [] as $entry) {
            if (($entry['room'] ?? null) === $roomHashId) {
                return (int) $entry['role'];
            }
        }

        return null;
    }

    private function cleanTenant(): void
    {
        self::$testTenant->run(function () {
            $userIds = LegacyUser::whereNotNull('idp_user_id')
                ->orWhere('username', 'like', 'import.%')
                ->pluck('id')->all();
            $roomIds = DB::table('au_rooms')->whereNotNull('idp_group_id')->pluck('id')->all();

            if ($roomIds !== []) {
                DB::table('au_rel_rooms_users')->whereIn('room_id', $roomIds)->delete();
                DB::table('au_rooms')->whereIn('id', $roomIds)->delete();
            }

            if ($userIds !== []) {
                DB::table('au_rel_rooms_users')->whereIn('user_id', $userIds)->delete();
                LegacyUser::whereIn('id', $userIds)->delete();
            }
        });

        $this->removeSeededStandardRoom();
    }
}
