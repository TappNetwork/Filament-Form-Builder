<?php

declare(strict_types=1);

use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Tapp\FilamentFormBuilder\Exports\FilamentFormUsersExport;
use Tapp\FilamentFormBuilder\Filament\Resources\FilamentFormResource\Pages\EditFilamentForm;
use Tapp\FilamentFormBuilder\Filament\Resources\FilamentFormResource\RelationManagers\FilamentFormUsersRelationManager;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
use Tapp\FilamentFormBuilder\Tests\Fixtures\TestFilamentFormPolicy;
use Tapp\FilamentFormBuilder\Tests\Fixtures\TestUser;

beforeEach(function (): void {
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    foreach ([
        'create_dynamic_filament_form_tables',
        'add_schema_to_filament_form_fields',
        'add_notification_emails_to_filament_forms_table',
        'change_label_to_text_in_filament_form_fields',
        'add_private_entries_to_filament_forms_table',
        'add_is_hidden_to_filament_form_fields',
    ] as $stub) {
        (require dirname(__DIR__)."/database/migrations/{$stub}.php.stub")->up();
    }

    config()->set('auth.providers.users.model', TestUser::class);

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $user = TestUser::query()->create([
        'name' => 'Admin User',
        'email' => 'admin@example.com',
        'password' => bcrypt('password'),
    ]);

    $this->actingAs($user);

    TestFilamentFormPolicy::$allowViewEntries = true;
});

function entriesExportForm(): FilamentForm
{
    $form = FilamentForm::query()->create([
        'name' => 'Feedback',
        'permit_guest_entries' => true,
        'locked' => false,
        'private_entries' => false,
    ]);

    $form->filamentFormFields()->create([
        'type' => 'TEXT',
        'label' => 'Comments',
        'required' => false,
        'order' => 1,
    ]);

    return $form;
}

function entriesExportUser(string $name, string $email): TestUser
{
    return TestUser::query()->create([
        'name' => $name,
        'email' => $email,
        'password' => bcrypt('password'),
    ]);
}

function entriesExportRecord(FilamentForm $form, ?TestUser $user, string $answer): FilamentFormUser
{
    return FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user?->id,
        'entry' => [
            ['type' => 'Text', 'field' => 'Comments', 'answer' => $answer],
        ],
    ]);
}

function entriesRelationManager(FilamentForm $form)
{
    return Livewire::test(FilamentFormUsersRelationManager::class, [
        'ownerRecord' => $form,
        'pageClass' => EditFilamentForm::class,
    ]);
}

function entriesExportFilename(FilamentForm $form): string
{
    return urlencode($form->name).'_form_entry_export'.now()->format('Y-m-dhis').'.csv';
}

it('defaults the entries header export option to off', function (): void {
    expect(config('filament-form-builder.export-entries-header-action'))->toBeFalse();
});

it('hides the Export header action when the option is off', function (): void {
    config(['filament-form-builder.export-entries-header-action' => false]);

    $form = entriesExportForm();
    entriesExportRecord($form, entriesExportUser('Pat Lee', 'pat@example.com'), 'Hello');

    entriesRelationManager($form)
        ->assertOk()
        ->assertActionDoesNotExist(TestAction::make('export')->table())
        ->assertActionVisible(TestAction::make('Export Selected')->table()->bulk());
});

it('does not register the Export header action when the option is off', function (): void {
    config(['filament-form-builder.export-entries-header-action' => false]);
    $this->travelTo(now()->startOfSecond());

    $form = entriesExportForm();
    entriesExportRecord($form, entriesExportUser('Pat Lee', 'pat@example.com'), 'Hello');

    Excel::fake();

    entriesRelationManager($form)
        ->assertActionDoesNotExist(TestAction::make('export')->table());

    expect(fn () => entriesRelationManager($form)->callAction(TestAction::make('export')->table()))
        ->toThrow(ActionNotResolvableException::class);
});

it('shows a visible Export header action when the option is enabled', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);

    $form = entriesExportForm();
    entriesExportRecord($form, entriesExportUser('Pat Lee', 'pat@example.com'), 'Hello');

    entriesRelationManager($form)
        ->assertOk()
        ->assertActionVisible(TestAction::make('export')->table())
        ->assertActionHasLabel(TestAction::make('export')->table(), 'Export');
});

it('exports every entry when no filter is applied', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);
    $this->travelTo(now()->startOfSecond());

    $form = entriesExportForm();
    $member = entriesExportUser('Pat Lee', 'pat@example.com');
    $userEntry = entriesExportRecord($form, $member, 'Member answer');
    $guestEntry = entriesExportRecord($form, null, 'Guest answer');

    Excel::fake();

    entriesRelationManager($form)
        ->callAction(TestAction::make('export')->table());

    Excel::assertDownloaded(entriesExportFilename($form), function (FilamentFormUsersExport $export) use ($userEntry, $guestEntry): bool {
        $ids = $export->query()->pluck('id')->sort()->values()->all();
        $userMap = $export->map($userEntry->fresh()->load('user'));
        $guestMap = $export->map($guestEntry->fresh()->load('user'));

        return $ids === collect([$userEntry->id, $guestEntry->id])->sort()->values()->all()
            && $export->headings() === ['name', 'created_at', 'updated_at', 'Comments']
            && $userMap[0] === 'Pat Lee'
            && (string) $userMap[1] === (string) $userEntry->created_at
            && (string) $userMap[2] === (string) $userEntry->updated_at
            && $userMap[3] === 'Member answer'
            && $guestMap[0] === 'Guest'
            && (string) $guestMap[1] === (string) $guestEntry->created_at
            && (string) $guestMap[2] === (string) $guestEntry->updated_at
            && $guestMap[3] === 'Guest answer';
    });
});

it('exports only the current filtered set', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);
    $this->travelTo(now()->startOfSecond());

    $form = entriesExportForm();
    $member = entriesExportUser('Pat Lee', 'pat@example.com');
    entriesExportRecord($form, $member, 'Member answer');
    $guestEntry = entriesExportRecord($form, null, 'Guest answer');

    Excel::fake();

    entriesRelationManager($form)
        ->filterTable('guest_entries')
        ->callAction(TestAction::make('export')->table());

    Excel::assertDownloaded(entriesExportFilename($form), function (FilamentFormUsersExport $export) use ($guestEntry): bool {
        return $export->query()->pluck('id')->all() === [$guestEntry->id]
            && $export->headings() === ['name', 'created_at', 'updated_at', 'Comments']
            && $export->map($guestEntry->fresh()->load('user'))[0] === 'Guest'
            && $export->map($guestEntry->fresh()->load('user'))[3] === 'Guest answer';
    });
});

it('matches the bulk export format', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);
    $this->travelTo(now()->startOfSecond());

    $form = entriesExportForm();
    $member = entriesExportUser('Pat Lee', 'pat@example.com');
    $userEntry = entriesExportRecord($form, $member, 'Member answer');
    $guestEntry = entriesExportRecord($form, null, 'Guest answer');
    $filename = entriesExportFilename($form);

    Excel::fake();

    entriesRelationManager($form)
        ->callAction(TestAction::make('export')->table());

    $headerExport = null;
    Excel::assertDownloaded($filename, function (FilamentFormUsersExport $export) use (&$headerExport): bool {
        $headerExport = $export;

        return true;
    });

    Excel::fake();

    entriesRelationManager($form)
        ->selectTableRecords([$userEntry, $guestEntry])
        ->callAction(TestAction::make('Export Selected')->table()->bulk());

    Excel::assertDownloaded($filename, function (FilamentFormUsersExport $export) use ($headerExport, $userEntry, $guestEntry): bool {
        $userMap = $export->map($userEntry->fresh()->load('user'));
        $guestMap = $export->map($guestEntry->fresh()->load('user'));
        $headerUserMap = $headerExport->map($userEntry->fresh()->load('user'));
        $headerGuestMap = $headerExport->map($guestEntry->fresh()->load('user'));

        return $export->headings() === $headerExport->headings()
            && $userMap[0] === $headerUserMap[0]
            && (string) $userMap[1] === (string) $headerUserMap[1]
            && (string) $userMap[2] === (string) $headerUserMap[2]
            && $userMap[3] === $headerUserMap[3]
            && $guestMap[0] === $headerGuestMap[0]
            && (string) $guestMap[1] === (string) $headerGuestMap[1]
            && (string) $guestMap[2] === (string) $headerGuestMap[2]
            && $guestMap[3] === $headerGuestMap[3];
    });
});

it('hides the Export header action when the user cannot view entries', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);

    Gate::policy(FilamentForm::class, TestFilamentFormPolicy::class);
    TestFilamentFormPolicy::$allowViewEntries = false;

    $form = entriesExportForm();
    $form->update(['private_entries' => true]);
    entriesExportRecord($form, entriesExportUser('Pat Lee', 'pat@example.com'), 'Hello');

    expect(FilamentFormUsersRelationManager::canViewForRecord($form->fresh(), EditFilamentForm::class))->toBeFalse();

    entriesRelationManager($form)->assertForbidden();
});

it('exports only entries matching the current table search', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);
    $this->travelTo(now()->startOfSecond());

    $form = entriesExportForm();
    $matched = entriesExportRecord($form, entriesExportUser('Pat Lee', 'pat@example.com'), 'Member answer');
    entriesExportRecord($form, entriesExportUser('Alex Kim', 'alex@example.com'), 'Other answer');

    Excel::fake();

    entriesRelationManager($form)
        ->searchTable('Pat Lee')
        ->callAction(TestAction::make('export')->table());

    Excel::assertDownloaded(entriesExportFilename($form), function (FilamentFormUsersExport $export) use ($matched): bool {
        return $export->query()->pluck('id')->all() === [$matched->id];
    });
});

it('does not export entries that belong to another form', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);
    $this->travelTo(now()->startOfSecond());

    $form = entriesExportForm();
    $ownEntry = entriesExportRecord($form, entriesExportUser('Pat Lee', 'pat@example.com'), 'Own answer');

    $otherForm = FilamentForm::query()->create([
        'name' => 'Other Form',
        'permit_guest_entries' => true,
        'locked' => false,
        'private_entries' => false,
    ]);
    entriesExportRecord($otherForm, entriesExportUser('Alex Kim', 'alex@example.com'), 'Other answer');

    Excel::fake();

    entriesRelationManager($form)
        ->callAction(TestAction::make('export')->table());

    Excel::assertDownloaded(entriesExportFilename($form), function (FilamentFormUsersExport $export) use ($ownEntry): bool {
        return $export->query()->pluck('id')->all() === [$ownEntry->id];
    });
});

it('keeps question columns when exporting a form with no entries', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);
    $this->travelTo(now()->startOfSecond());

    $form = entriesExportForm();

    Excel::fake();

    entriesRelationManager($form)
        ->callAction(TestAction::make('export')->table());

    Excel::assertDownloaded(entriesExportFilename($form), function (FilamentFormUsersExport $export): bool {
        return $export->query()->count() === 0
            && $export->headings() === ['name', 'created_at', 'updated_at', 'Comments'];
    });
});

it('shows the Export header action when the user can view entries', function (): void {
    config(['filament-form-builder.export-entries-header-action' => true]);

    Gate::policy(FilamentForm::class, TestFilamentFormPolicy::class);
    TestFilamentFormPolicy::$allowViewEntries = true;

    $form = entriesExportForm();
    $form->update(['private_entries' => true]);
    entriesExportRecord($form, entriesExportUser('Pat Lee', 'pat@example.com'), 'Hello');

    entriesRelationManager($form)
        ->assertActionVisible(TestAction::make('export')->table())
        ->assertActionVisible(TestAction::make('Export Selected')->table()->bulk());
});
