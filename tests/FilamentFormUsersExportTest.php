<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Tapp\FilamentFormBuilder\Exports\FilamentFormUsersExport;
use Tapp\FilamentFormBuilder\Models\FilamentForm;
use Tapp\FilamentFormBuilder\Models\FilamentFormUser;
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
});

function exportTestForm(string $label = 'Comments'): FilamentForm
{
    $form = FilamentForm::query()->create([
        'name' => 'Feedback',
        'permit_guest_entries' => true,
        'locked' => false,
    ]);

    $form->filamentFormFields()->create([
        'type' => 'TEXT',
        'label' => $label,
        'required' => false,
        'order' => 1,
    ]);

    return $form;
}

it('neutralizes csv formula cells in names, answers, and question headings', function (): void {
    $form = exportTestForm('=Question');
    $user = TestUser::query()->create([
        'name' => '+Pat Lee',
        'email' => 'pat@example.com',
        'password' => bcrypt('password'),
    ]);

    $entry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => $user->id,
        'entry' => [
            ['type' => 'Text', 'field' => '=Question', 'answer' => '@SUM(A1)'],
        ],
    ]);

    FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'user_id' => null,
        'entry' => [
            ['type' => 'Text', 'field' => '=Question', 'answer' => '-2+3'],
        ],
    ]);

    $export = new FilamentFormUsersExport(
        FilamentFormUser::query()->where('filament_form_id', $form->id)->orderBy('id'),
        $form,
    );

    expect($export->headings())->toBe(['name', 'created_at', 'updated_at', "'=Question"])
        ->and($export->map($entry->fresh()->load('user'))[0])->toBe("'+Pat Lee")
        ->and($export->map($entry->fresh()->load('user'))[3])->toBe("'@SUM(A1)")
        ->and($export->map(FilamentFormUser::query()->whereNull('user_id')->first()->load('user'))[3])->toBe("'-2+3");
});

it('prefixes tab and carriage-return formula cells', function (): void {
    $form = exportTestForm("\tHidden");
    $entry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'entry' => [
            ['type' => 'Text', 'field' => "\tHidden", 'answer' => "\r=1+1"],
        ],
    ]);

    $export = new FilamentFormUsersExport(
        FilamentFormUser::query()->whereKey($entry->id),
        $form,
    );

    expect($export->headings()[3])->toBe("'\tHidden")
        ->and($export->map($entry->fresh()->load('user'))[3])->toBe("'\r=1+1");
});

it('keeps boolean answers in the pre-PR TRUE and blank CSV form', function (): void {
    $form = exportTestForm('Agree');
    $form->filamentFormFields()->create([
        'type' => 'TOGGLE',
        'label' => 'Decline',
        'required' => false,
        'order' => 2,
    ]);
    $form->filamentFormFields()->create([
        'type' => 'REPEATER',
        'label' => 'Rows',
        'required' => false,
        'order' => 3,
    ]);

    $entry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'entry' => [
            ['type' => 'Toggle', 'field' => 'Agree', 'answer' => true],
            ['type' => 'Toggle', 'field' => 'Decline', 'answer' => false],
            ['type' => 'Repeater', 'field' => 'Rows', 'answer' => [['ok' => true, 'no' => false]]],
        ],
    ]);

    $export = new FilamentFormUsersExport(
        FilamentFormUser::query()->whereKey($entry->id),
        $form,
    );

    $mapped = $export->map($entry->fresh()->load('user'));
    $prePrAnswers = [true, false, json_encode([['ok' => true, 'no' => false]])];

    $csvRows = array_map('str_getcsv', preg_split("/\r\n|\n|\r/", trim(Excel::raw($export, ExcelFormat::CSV))) ?: []);

    expect($mapped[3])->toBe($prePrAnswers[0])
        ->and($mapped[4])->toBe($prePrAnswers[1])
        ->and($mapped[5])->toBe($prePrAnswers[2])
        ->and($csvRows[1][3])->toBe('TRUE')
        ->and($csvRows[1][4])->toBe('')
        ->and($csvRows[1][5])->toBe('[{"ok":true,"no":false}]');
});

it('neutralizes formula characters after leading whitespace or control characters', function (): void {
    $form = exportTestForm('Comments');

    $cases = [
        '  =1+1',
        "\n+SUM(A1)",
        "\x01@cmd",
        "\t-2+3",
    ];

    foreach ($cases as $index => $answer) {
        FilamentFormUser::query()->create([
            'filament_form_id' => $form->id,
            'entry' => [
                ['type' => 'Text', 'field' => 'Comments', 'answer' => $answer],
            ],
        ]);
    }

    $export = new FilamentFormUsersExport(
        FilamentFormUser::query()->where('filament_form_id', $form->id)->orderBy('id'),
        $form,
    );

    $mapped = $export->query()->with('user')->orderBy('id')->get()
        ->map(fn (FilamentFormUser $entry): mixed => $export->map($entry)[3])
        ->all();

    expect($mapped)->toBe([
        "'  =1+1",
        "'\n+SUM(A1)",
        "'\x01@cmd",
        "'\t-2+3",
    ]);
});

it('leaves plain negative numbers and booleans unquoted', function (): void {
    $form = exportTestForm('Score');
    $form->filamentFormFields()->create([
        'type' => 'TOGGLE',
        'label' => 'Agree',
        'required' => false,
        'order' => 2,
    ]);

    $entry = FilamentFormUser::query()->create([
        'filament_form_id' => $form->id,
        'entry' => [
            ['type' => 'Text', 'field' => 'Score', 'answer' => '-12.5'],
            ['type' => 'Toggle', 'field' => 'Agree', 'answer' => true],
        ],
    ]);

    $export = new FilamentFormUsersExport(
        FilamentFormUser::query()->whereKey($entry->id),
        $form,
    );

    $mapped = $export->map($entry->fresh()->load('user'));

    expect($mapped[3])->toBe('-12.5')
        ->and($mapped[4])->toBeTrue();
});

it('maps 1000 entries in roughly linear time', function (): void {
    $form = exportTestForm();
    $now = now();

    $rows = [];
    for ($i = 1; $i <= 1000; $i++) {
        $rows[] = [
            'filament_form_id' => $form->id,
            'user_id' => null,
            'entry' => json_encode([
                ['type' => 'Text', 'field' => 'Comments', 'answer' => 'Answer '.$i],
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    FilamentFormUser::query()->insert($rows);

    $export = new FilamentFormUsersExport(
        FilamentFormUser::query()->where('filament_form_id', $form->id)->orderBy('id'),
        $form,
    );

    $started = hrtime(true);
    $export->headings();
    $mapped = 0;
    foreach ($export->query()->with('user')->cursor() as $entry) {
        $export->map($entry);
        $mapped++;
    }
    $elapsedMs = (hrtime(true) - $started) / 1_000_000;

    expect($mapped)->toBe(1000)
        ->and($elapsedMs)->toBeLessThan(2000);
});
