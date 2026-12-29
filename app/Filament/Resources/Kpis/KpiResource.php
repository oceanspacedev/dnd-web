<?php

namespace App\Filament\Resources\Kpis;

use App\Filament\Resources\Kpis\Pages\CreateKpi;
use App\Filament\Resources\Kpis\Pages\EditKpi;
use App\Filament\Resources\Kpis\Pages\ListKpis;
use App\Jobs\SendKpiReminderEmailJob;
use App\Jobs\SendKpiReminderWhatsAppJob;
use App\Models\Kpi;
use App\Models\KpiDescription;
use App\Models\KpiDetail;
use App\Models\KpiReminderSetting;
use App\Models\Position;
use App\Models\User;
use App\Services\ApprovalScopeService;
use App\Services\DataAccessService;
use App\Services\KpiCacheService;
use Exception;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;

class KpiResource extends Resource
{
    protected static ?string $model = Kpi::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-list-bullet';

    protected static ?string $navigationLabel = 'KPI';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        // Check if we're creating a new record or editing an existing one
        $isCreate = ! $schema->getRecord();

        if ($isCreate) {
            return static::createForm($schema);
        } else {
            return static::editForm($schema);
        }
    }

    // Form for creating new KPIs (bulk approach)
    public static function createForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('KPI Information')
                    ->schema([
                        Select::make('position_id')
                            ->label('Job Position')
                            ->options(function () {
                                return KpiCacheService::getPositionsForUser();
                            })
                            ->searchable()
                            ->required(),

                        Hidden::make('kpi_type_id')
                            ->default(3),

                        DatePicker::make('date')
                            ->label('Month')
                            ->displayFormat('m/Y')
                            ->format('m/Y')
                            ->native(false)
                            ->required(),
                    ])->columns(2),

                Tabs::make('KPI Categories')
                    ->tabs([
                        Tab::make('MAIN JOB')
                            ->schema([
                                Hidden::make('kpi_category_id_main')
                                    ->default(3),

                                TextInput::make('percentageMain')
                                    ->label('Percentage %')
                                    ->required()
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->placeholder('Enter percentage for Main Job'),

                                Repeater::make('kpi_details_main')
                                    ->label('KPI Descriptions')
                                    ->table([
                                        TableColumn::make('Deskripsi')
                                            ->markAsRequired(),
                                        TableColumn::make('start')
                                            ->width('15%'),
                                        TableColumn::make('end')
                                            ->width('15%'),
                                        TableColumn::make('Count Type')
                                            ->width('15%')
                                            ->markAsRequired(),
                                        TableColumn::make('Value Plan')
                                            ->width('10%'),
                                        TableColumn::make('Subtasks')
                                            ->width('10%'),
                                    ])
                                    ->schema([
                                        Select::make('kpi_description_id_main')
                                            ->label('KPI Description')
                                            ->searchable()
                                            ->options(function () {
                                                return KpiCacheService::getKpiDescriptionsByCategory(3);
                                            })
                                            ->createOptionForm([
                                                TextInput::make('description')
                                                    ->required(),
                                                Hidden::make('kpi_category_id')
                                                    ->default(3),
                                                Toggle::make('is_negative')
                                                    ->label('Lower is Better (Negative KPI)')
                                                    ->default(false),
                                            ])
                                            ->createOptionAction(fn (Action $action): Action => $action->visible(fn (): bool => static::canCreateKpiDescriptions()))
                                            ->createOptionUsing(function (array $data) {
                                                abort_unless(static::canCreateKpiDescriptions(), 403);

                                                $description = KpiDescription::create([
                                                    'description' => $data['description'],
                                                    'kpi_category_id' => 3, // Kategori tab ditetapkan di server, bukan dari field Hidden klien
                                                    'is_negative' => $data['is_negative'] ?? false,
                                                ]);

                                                return $description->id;
                                            })
                                            ->required(),

                                        DatePicker::make('startMain')
                                            ->label('Start Date')
                                            ->native(false),

                                        DatePicker::make('endMain')
                                            ->label('End Date')
                                            ->native(false),

                                        Select::make('count_typeMain')
                                            ->label('Count Type')
                                            ->options([
                                                'NON' => 'NON',
                                                'RESULT' => 'RESULT',
                                            ])
                                            ->required()
                                            ->live(),

                                        TextInput::make('value_planMain')
                                            ->label('Value Plan')
                                            ->numeric()
                                            ->minValue(1)
                                            ->required(fn (Get $get) => $get('count_typeMain') === 'RESULT')
                                            ->disabled(fn (Get $get) => $get('count_typeMain') !== 'RESULT'),

                                        // Replace Forms\Components\Actions with direct Repeater
                                        Repeater::make('subtasks')
                                            ->label('Subtasks')
                                            ->schema([
                                                TextInput::make('description')
                                                    ->label('Subtask')
                                                    ->required(),
                                            ])
                                            ->columns(1)
                                            ->collapsed()
                                            ->collapsible()
                                            ->itemLabel(fn (array $state): ?string => $state['description'] ?? 'New Subtask')
                                            ->defaultItems(0)
                                            ->addActionLabel('Add Subtask'),
                                    ])
                                    ->columnSpan('full')
                                    ->defaultItems(0),
                            ]),

                        Tab::make('ADMINISTRATION')
                            ->schema([
                                Hidden::make('kpi_category_id_adm')
                                    ->default(1),

                                TextInput::make('percentageAdm')
                                    ->label('Percentage %')
                                    ->required()
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->placeholder('Enter percentage for Administration'),

                                Repeater::make('kpi_details_adm')
                                    ->label('KPI Descriptions')
                                    ->table([
                                        TableColumn::make('Deskripsi')
                                            ->markAsRequired(),
                                        TableColumn::make('start')
                                            ->width('15%'),
                                        TableColumn::make('end')
                                            ->width('15%'),
                                        TableColumn::make('Count Type')
                                            ->width('15%')
                                            ->markAsRequired(),
                                        TableColumn::make('Value Plan')
                                            ->width('10%'),
                                        TableColumn::make('Subtasks')
                                            ->width('10%'),
                                    ])
                                    ->schema([
                                        Select::make('kpi_description_id_adm')
                                            ->label('KPI Description')
                                            ->searchable()
                                            ->options(function () {
                                                return KpiCacheService::getKpiDescriptionsByCategory(1);
                                            })
                                            ->createOptionForm([
                                                TextInput::make('description')
                                                    ->required(),
                                                Hidden::make('kpi_category_id')
                                                    ->default(1),
                                                Toggle::make('is_negative')
                                                    ->label('Lower is Better (Negative KPI)')
                                                    ->default(false),
                                            ])
                                            ->createOptionAction(fn (Action $action): Action => $action->visible(fn (): bool => static::canCreateKpiDescriptions()))
                                            ->createOptionUsing(function (array $data) {
                                                abort_unless(static::canCreateKpiDescriptions(), 403);

                                                $description = KpiDescription::create([
                                                    'description' => $data['description'],
                                                    'kpi_category_id' => 1, // Kategori tab ditetapkan di server, bukan dari field Hidden klien
                                                    'is_negative' => $data['is_negative'] ?? false,
                                                ]);

                                                return $description->id;
                                            })
                                            ->required(),

                                        DatePicker::make('start')
                                            ->label('Start Date')
                                            ->native(false),

                                        DatePicker::make('end')
                                            ->label('End Date')
                                            ->native(false),

                                        Select::make('count_type')
                                            ->label('Count Type')
                                            ->options([
                                                'NON' => 'NON',
                                                'RESULT' => 'RESULT',
                                            ])
                                            ->required()
                                            ->live(),

                                        TextInput::make('value_plan')
                                            ->label('Value Plan')
                                            ->numeric()
                                            ->minValue(1)
                                            ->required(fn (Get $get) => $get('count_type') === 'RESULT')
                                            ->disabled(fn (Get $get) => $get('count_type') !== 'RESULT'),

                                        // Replace Forms\Components\Actions with direct Repeater
                                        Repeater::make('subtasks')
                                            ->label('Subtasks')
                                            ->schema([
                                                TextInput::make('description')
                                                    ->label('Subtask')
                                                    ->required(),
                                            ])
                                            ->columns(1)
                                            ->collapsed()
                                            ->collapsible()
                                            ->itemLabel(fn (array $state): ?string => $state['description'] ?? 'New Subtask')
                                            ->defaultItems(0)
                                            ->addActionLabel('Add Subtask'),
                                    ])
                                    ->columnSpan('full')
                                    ->defaultItems(0),
                            ]),

                        Tab::make('REPORTING')
                            ->schema([
                                Hidden::make('kpi_category_id_rep')
                                    ->default(2),

                                TextInput::make('percentageRep')
                                    ->label('Percentage %')
                                    ->required()
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->placeholder('Enter percentage for Reporting'),

                                Repeater::make('kpi_details_rep')
                                    ->label('KPI Descriptions')
                                    ->table([
                                        TableColumn::make('Deskripsi')
                                            ->markAsRequired(),
                                        TableColumn::make('start')
                                            ->width('15%'),
                                        TableColumn::make('end')
                                            ->width('15%'),
                                        TableColumn::make('Count Type')
                                            ->width('15%')
                                            ->markAsRequired(),
                                        TableColumn::make('Value Plan')
                                            ->width('10%'),
                                        TableColumn::make('Subtasks')
                                            ->width('10%'),
                                    ])
                                    ->schema([
                                        Select::make('kpi_description_id_rep')
                                            ->label('KPI Description')
                                            ->searchable()
                                            ->options(function () {
                                                return KpiCacheService::getKpiDescriptionsByCategory(2);
                                            })
                                            ->createOptionForm([
                                                TextInput::make('description')
                                                    ->required(),
                                                Hidden::make('kpi_category_id')
                                                    ->default(2),
                                                Toggle::make('is_negative')
                                                    ->label('Lower is Better (Negative KPI)')
                                                    ->default(false),
                                            ])
                                            ->createOptionAction(fn (Action $action): Action => $action->visible(fn (): bool => static::canCreateKpiDescriptions()))
                                            ->createOptionUsing(function (array $data) {
                                                abort_unless(static::canCreateKpiDescriptions(), 403);

                                                $description = KpiDescription::create([
                                                    'description' => $data['description'],
                                                    'kpi_category_id' => 2, // Kategori tab ditetapkan di server, bukan dari field Hidden klien
                                                    'is_negative' => $data['is_negative'] ?? false,
                                                ]);

                                                return $description->id;
                                            })
                                            ->required(),

                                        DatePicker::make('startRep')
                                            ->label('Start Date')
                                            ->native(false),

                                        DatePicker::make('endRep')
                                            ->label('End Date')
                                            ->native(false),

                                        Select::make('count_typeRep')
                                            ->label('Count Type')
                                            ->options([
                                                'NON' => 'NON',
                                                'RESULT' => 'RESULT',
                                            ])
                                            ->required()
                                            ->live(),

                                        TextInput::make('value_planRep')
                                            ->label('Value Plan')
                                            ->numeric()
                                            ->minValue(1)
                                            ->required(fn (Get $get) => $get('count_typeRep') === 'RESULT')
                                            ->disabled(fn (Get $get) => $get('count_typeRep') !== 'RESULT'),

                                        // Replace Forms\Components\Actions with direct Repeater
                                        Repeater::make('subtasks')
                                            ->label('Subtasks')
                                            ->schema([
                                                TextInput::make('description')
                                                    ->label('Subtask')
                                                    ->required(),
                                            ])
                                            ->columns(1)
                                            ->collapsed()
                                            ->collapsible()
                                            ->itemLabel(fn (array $state): ?string => $state['description'] ?? 'New Subtask')
                                            ->defaultItems(0)
                                            ->addActionLabel('Add Subtask'),
                                    ])
                                    ->columnSpan('full')
                                    ->defaultItems(0),
                            ]),
                    ])
                    ->columnSpan('full'),
            ]);
    }

    // Form for editing existing KPIs (original form)
    public static function editForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        Select::make('user_id')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => static::visibleUsersQuery()
                                ->where('nama_lengkap', 'like', "%{$search}%")
                                ->limit(50)
                                ->pluck('nama_lengkap', 'id')
                            )
                            ->getOptionLabelUsing(fn ($value, ?Model $record): ?string => static::ownerLabel($value, $record))
                            ->required()
                            ->disabled(),
                        DatePicker::make('date')
                            ->label('Periode')
                            ->native(false)
                            ->displayFormat('m/Y')
                            ->required()
                            ->disabled(),
                    ])->columns('2'),

                Section::make()
                    ->schema([
                        Select::make('kpi_category_id')
                            ->label('KPI Category')
                            ->options(function () {
                                return KpiCacheService::getKpiCategories();
                            })
                            ->disabled(),
                        TextInput::make('percentage')
                            ->label('Percentage %')
                            ->required()
                            ->numeric()
                            ->placeholder('Enter Percentage'),

                        Repeater::make('kpi_detail')
                            // Label deskripsi tiap baris dibaca dari relasi kpi_description: muat sekaligus untuk semua
                            // baris (tanpa query bila sudah dimuat bersama KPI-nya), juga saat form dirender ulang.
                            ->relationship('kpi_detail', modifyRecordsUsing: function (Collection $records): Collection {
                                if ($records instanceof EloquentCollection) {
                                    $records->loadMissing('kpi_description');
                                }

                                return $records;
                            })
                            ->table([
                                TableColumn::make('Deskripsi')
                                    ->markAsRequired(),
                                TableColumn::make('start')
                                    ->width('12%'),
                                TableColumn::make('end')
                                    ->width('12%'),
                                TableColumn::make('Count Type')
                                    ->width('12%')
                                    ->markAsRequired(),
                                TableColumn::make('Value Plan')
                                    ->width('10%'),
                                TableColumn::make('Subtasks')
                                    ->width('10%'),
                            ])
                            ->schema([
                                Select::make('kpi_description_id')
                                    ->label('KPI Description')
                                    ->searchable()
                                    ->getSearchResultsUsing(fn (string $search) => KpiDescription::where('description', 'like', "%{$search}%")
                                        ->limit(50)
                                        ->pluck('description', 'id')
                                    )
                                    ->getOptionLabelUsing(fn ($value, ?Model $record): ?string => static::descriptionLabel($value, $record))
                                    ->createOptionForm([
                                        TextInput::make('description')
                                            ->required(),
                                        Hidden::make('kpi_category_id')
                                            ->default(fn (Get $get) => $schema->getRecord()?->kpi_category_id),
                                        Toggle::make('is_negative')
                                            ->label('Lower is Better (Negative KPI)')
                                            ->default(false),
                                    ])
                                    ->createOptionAction(fn (Action $action): Action => $action->visible(fn (): bool => static::canCreateKpiDescriptions($schema->getRecord())))
                                    ->createOptionUsing(function (array $data) use ($schema) {
                                        abort_unless(static::canCreateKpiDescriptions($schema->getRecord()), 403);

                                        $description = KpiDescription::create([
                                            'description' => $data['description'],
                                            // Kategori diambil dari KPI yang diedit di server; field Hidden klien hanya cadangan.
                                            'kpi_category_id' => $schema->getRecord()?->kpi_category_id ?? $data['kpi_category_id'] ?? null,
                                            'is_negative' => $data['is_negative'] ?? false,
                                        ]);

                                        return $description->id;
                                    })
                                    ->required(),
                                DatePicker::make('start')
                                    ->label('Start Date'),
                                DatePicker::make('end')
                                    ->label('End Date'),
                                Select::make('count_type')
                                    ->live()
                                    ->searchable()
                                    ->label('Count Type')
                                    ->options([
                                        'NON' => 'NON',
                                        'RESULT' => 'RESULT',
                                    ])
                                    ->required()
                                    ->afterStateUpdated(function ($state, callable $set) {
                                        $set('value_plan', null);
                                    }),
                                TextInput::make('value_plan')
                                    ->numeric()
                                    ->label('Value Plan')
                                    ->minValue(1)
                                    ->required(fn (callable $get) => $get('count_type') === 'RESULT')
                                    ->disabled(fn (callable $get) => $get('count_type') !== 'RESULT'),
                                Actions::make([
                                    Action::make('manage_subtasks')
                                        // Subtask langsung disimpan (bukan lewat simpan form) dan modal View memuat aksi
                                        // ini juga, jadi cek policy update KPI induknya: KPI yang hanya boleh dilihat
                                        // (mis. milik akun ADMIN lain bagi admin badan usaha tertentu) tidak berubah.
                                        ->authorize(fn ($record): bool => static::canManageSubtasks($record, $schema->getRecord()))
                                        ->hiddenLabel()
                                        ->icon('heroicon-o-clipboard-document-list')
                                        ->color('primary')
                                        ->size('sm')
                                        ->modalWidth('lg')
                                        ->modalHeading('Manage Subtasks')
                                        ->schema([
                                            Hidden::make('kpi_detail_id'),
                                            Repeater::make('subtasks')
                                                ->schema([
                                                    TextInput::make('description')
                                                        ->label('Subtask')
                                                        ->required()
                                                        ->columnSpanFull(),
                                                ])
                                                ->columnSpanFull()
                                                ->columns(1)
                                                ->addActionLabel('Add Subtask')
                                                ->itemLabel(fn (array $state): ?string => $state['description'] ?? 'New Subtask')
                                                ->defaultItems(0)
                                                ->reorderable()
                                                ->lazy(),
                                        ])
                                        ->fillForm(function ($record) {
                                            $subtasks = [];

                                            if (isset($record->subtasks)) {
                                                if (is_string($record->subtasks)) {
                                                    try {
                                                        $decoded = json_decode($record->subtasks, true);
                                                        if (is_array($decoded)) {
                                                            $subtasks = $decoded;
                                                        }
                                                    } catch (Exception $e) {
                                                        // If decoding fails, use empty array
                                                    }
                                                } elseif (is_array($record->subtasks)) {
                                                    $subtasks = $record->subtasks;
                                                }
                                            }

                                            return [
                                                'kpi_detail_id' => $record->id,
                                                'subtasks' => $subtasks,
                                            ];
                                        })
                                        ->action(function (array $data, $record) use ($schema) {
                                            abort_unless(static::canManageSubtasks($record, $schema->getRecord()), 403);

                                            $record->subtasks = $data['subtasks'] ?? [];
                                            $record->save();
                                        }),
                                ]),
                            ])
                            ->columnSpan('full'),
                    ])
                    ->columns(2)
                    ->collapsible(),
            ]);
    }

    // Rest of the code remains the same
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.position.name')
                    ->searchable(),
                TextColumn::make('user.nama_lengkap')
                    ->searchable(),
                TextColumn::make('kpi_category.name')
                    ->label('Kategori'),
                TextColumn::make('kpi_type.name')
                    ->label('Type'),
                TextColumn::make('date')
                    ->label('Periode')
                    ->dateTime('F Y'),
                TextColumn::make('percentage')
                    ->label('Persentase')
                    ->alignment(Alignment::Center)
                    ->numeric()
                    ->formatStateUsing(fn ($state) => "{$state}%"),
            ])
            ->defaultSort('created_at', 'desc')
            ->deferLoading()
            ->paginationPageOptions([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            // Opsi filter hanya dari KPI yang tampil di daftar aktor, agar salah penetapan KPI
            // (per posisi / per karyawan) bisa disaring lalu dihapus lewat aksi massal.
            ->filters([
                SelectFilter::make('position')
                    ->label('Posisi')
                    ->options(fn (): array => static::positionFilterOptions())
                    ->multiple()
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $positionIds = array_filter((array) ($data['values'] ?? []));

                        return $positionIds === []
                            ? $query
                            : $query->whereHas('user', fn (Builder $users): Builder => $users->whereIn('position_id', $positionIds));
                    }),
                SelectFilter::make('user')
                    ->label('Karyawan')
                    ->relationship('user', 'nama_lengkap', fn (Builder $query): Builder => $query
                        ->whereIn('users.id', static::listedKpiQuery()->select('kpis.user_id')))
                    ->multiple()
                    ->searchable()
                    ->preload(),
                // Seluruh bawahan seorang atasan di approval line (semua tingkat), tanpa atasan itu sendiri.
                SelectFilter::make('supervisor')
                    ->label('Atasan (seluruh bawahan)')
                    ->options(fn (): array => static::supervisorFilterOptions())
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $supervisorId = (int) ($data['value'] ?? 0);

                        return $supervisorId > 0
                            ? $query->whereIn('kpis.user_id', ApprovalScopeService::getAllSubordinateIds($supervisorId))
                            : $query;
                    }),
                SelectFilter::make('kpi_category')
                    ->label('Kategori')
                    ->relationship('kpi_category', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('kpi_type')
                    ->label('Type')
                    ->relationship('kpi_type', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('period')
                    ->label('Periode')
                    ->options(fn (): array => static::periodFilterOptions())
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $period = (string) ($data['value'] ?? '');

                        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1) {
                            return $query;
                        }

                        $start = Date::createFromFormat('!Y-m', $period);

                        return $query->whereBetween('kpis.date', [$start, $start->copy()->endOfMonth()]);
                    }),
            ])
            ->filtersFormColumns(2)
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('send_reminder')
                    ->label('Kirim Pengingat')
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->visible(fn (Kpi $record): bool => static::canSendReminder($record))
                    ->modalHeading(fn (Kpi $record) => 'Kirim Pengingat Pengisian KPI ke '.($record->user?->nama_lengkap ?? 'Karyawan'))
                    ->modalSubmitActionLabel('Kirim Pengingat')
                    ->schema([
                        Select::make('setting_id')
                            ->label('Aturan Pengingat')
                            ->options(fn (): array => KpiReminderSetting::query()
                                ->where('type', 'pengisian_kpi')
                                ->where('is_active', true)
                                ->orderBy('title')
                                ->pluck('title', 'id')
                                ->all())
                            ->searchable()
                            ->preload()
                            ->required()
                            ->helperText('Pilih aturan aktif yang menentukan template, tenggat, dan saluran pengiriman.'),
                        CheckboxList::make('channels')
                            ->label('Saluran Pengiriman')
                            ->options([
                                'email' => 'Email',
                                'whatsapp' => 'WhatsApp',
                            ])
                            ->default(['email', 'whatsapp'])
                            ->required()
                            ->helperText('Hanya saluran yang aktif pada pengaturan pengingat yang akan digunakan.'),
                        Textarea::make('custom_message')
                            ->label('Pesan Tambahan / Kustom (Opsional)')
                            ->placeholder('Masukkan pesan tambahan jika ada, atau biarkan kosong untuk menggunakan template standar.')
                            ->rows(4),
                    ])
                    ->action(function (Kpi $record, array $data) {
                        // Cek ulang di server: admin dan pemilik KPI masih dalam cakupan aktor.
                        abort_unless(static::canSendReminder($record), 403);

                        $user = $record->user;
                        if (! $user) {
                            Notification::make()
                                ->title('User tidak ditemukan')
                                ->danger()
                                ->send();

                            return;
                        }

                        $setting = static::resolveActiveReminderSetting(
                            'pengisian_kpi',
                            (int) ($data['setting_id'] ?? 0),
                        );
                        if (! $setting) {
                            return;
                        }

                        $requestedChannels = is_array($data['channels'] ?? null)
                            ? array_values(array_intersect(['email', 'whatsapp'], $data['channels']))
                            : [];
                        $customMsg = trim((string) ($data['custom_message'] ?? ''));

                        $periodDate = Date::parse($record->date)->startOfMonth();
                        $tenggatDay = (int) $setting->deadline_day;
                        $deadlineDate = $periodDate->copy()->day(min($tenggatDay, $periodDate->daysInMonth));
                        $tenggatLabel = $deadlineDate->format('d M Y');
                        $periodeLabel = $periodDate->isoFormat('MMMM YYYY');
                        $link = config('app.url', 'http://localhost').'/admin/kpis';

                        $placeholders = [
                            '{nama}' => $user->nama_lengkap,
                            '{tenggat}' => $tenggatLabel,
                            '{periode}' => $periodeLabel,
                            '{link}' => $link,
                        ];

                        $sentChannels = [];
                        $failedChannels = [];
                        $skippedChannels = [];

                        if (in_array('email', $requestedChannels, true)) {
                            if (! $setting->send_email) {
                                $skippedChannels[] = 'Email (dinonaktifkan pada pengaturan)';
                            } elseif (empty($user->email)) {
                                $skippedChannels[] = 'Email (alamat tidak tersedia)';
                            } else {
                                $subjectTemplate = filled($setting->email_subject)
                                    ? (string) $setting->email_subject
                                    : 'Pengingat Pengisian KPI - {periode}';
                                $subject = strtr($subjectTemplate, $placeholders);
                                $bodyTemplate = filled($setting->email_body)
                                    ? (string) $setting->email_body
                                    : KpiReminderSetting::getDefaultEmailTemplate('pengisian_kpi');
                                $body = strtr($bodyTemplate, $placeholders);
                                if ($customMsg !== '') {
                                    $body .= "\n\nPesan Tambahan:\n".$customMsg;
                                }

                                SendKpiReminderEmailJob::dispatch(
                                    $setting->id,
                                    $user->id,
                                    $user->email,
                                    $subject,
                                    $body,
                                );
                                $sentChannels[] = 'Email';
                            }
                        }

                        if (in_array('whatsapp', $requestedChannels, true)) {
                            if (! $setting->send_whatsapp) {
                                $skippedChannels[] = 'WhatsApp (dinonaktifkan pada pengaturan)';
                            } elseif (empty($user->no_hp)) {
                                $skippedChannels[] = 'WhatsApp (No. HP tidak tersedia)';
                            } else {
                                $waTemplate = filled($setting->whatsapp_template)
                                    ? (string) $setting->whatsapp_template
                                    : KpiReminderSetting::getDefaultWhatsappTemplate('pengisian_kpi');
                                $waMessage = strtr($waTemplate, $placeholders);
                                if ($customMsg !== '') {
                                    $waMessage .= "\n\n*Pesan Tambahan:*\n".$customMsg;
                                }

                                SendKpiReminderWhatsAppJob::dispatch(
                                    $setting->id,
                                    $user->id,
                                    (string) $user->no_hp,
                                    $waMessage,
                                );
                                $sentChannels[] = 'WhatsApp';
                            }
                        }

                        static::notifyManualReminderResult(
                            $user,
                            $sentChannels,
                            $failedChannels,
                            $skippedChannels,
                        );
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Cek policy per KPI: admin badan usaha tertentu melihat KPI akun ADMIN lain di badan usahanya
                    // tetapi tidak boleh menghapusnya.
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords(),
                ]),
            ]);
    }

    /**
     * Label pemilik KPI di form edit/lihat. Bila relasi user KPI sudah dimuat (render pertama, modal lihat dari
     * tabel) label diambil dari sana tanpa query; selain itu dicari di cakupan aktor.
     */
    protected static function ownerLabel(mixed $value, ?Model $kpi): ?string
    {
        if ($kpi instanceof Kpi
            && (int) $kpi->user_id === (int) $value
            && $kpi->relationLoaded('user')
            && $kpi->user instanceof User) {
            return $kpi->user->nama_lengkap;
        }

        return static::visibleUsersQuery()->find($value)?->nama_lengkap;
    }

    /**
     * Label deskripsi pada baris repeater detail KPI. Baris yang sudah tersimpan memakai relasi
     * kpi_description yang dimuat sekaligus oleh repeater (tanpa query per baris); baris baru atau deskripsi
     * yang baru diganti di form dicari satu per satu.
     */
    protected static function descriptionLabel(mixed $value, ?Model $detail): ?string
    {
        if ($detail instanceof KpiDetail && $detail->relationLoaded('kpi_description')) {
            $description = $detail->kpi_description;

            // Hanya bila relasi yang dimuat memang deskripsi yang diminta (isian bisa sudah diganti).
            if ($description instanceof KpiDescription && (int) $description->getKey() === (int) $value) {
                return $description->description;
            }
        }

        return KpiDescription::find($value)?->description;
    }

    /**
     * Tambah indikator KPI langsung (ikon +) dari form Buat/Ubah KPI terbuka untuk akun yang berhak
     * membuat KPI atau mengubah KPI tersebut (super admin, admin area, maupun atasan manajerial).
     */
    protected static function canCreateKpiDescriptions(?Model $kpi = null): bool
    {
        $actor = Auth::user();

        if (! $actor instanceof User) {
            return false;
        }

        return $kpi instanceof Kpi
            ? $actor->can('update', $kpi)
            : $actor->can('create', Kpi::class);
    }

    /**
     * KPI yang tampil di daftar aktor (cakupan sama dengan tabel), tanpa eager load: dasar opsi filter.
     *
     * @return Builder<Kpi>
     */
    protected static function listedKpiQuery(): Builder
    {
        return static::getEloquentQuery()->setEagerLoads([]);
    }

    /**
     * Posisi dari pemilik KPI yang tampil di daftar aktor.
     *
     * @return array<int, string>
     */
    protected static function positionFilterOptions(): array
    {
        return Position::query()
            ->whereIn('id', User::query()
                ->whereIn('users.id', static::listedKpiQuery()->select('kpis.user_id'))
                ->select('position_id'))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * Atasan (semua tingkat di approval line) dari pemilik KPI yang tampil di daftar aktor.
     *
     * @return array<int, string>
     */
    protected static function supervisorFilterOptions(): array
    {
        $ownerIds = static::listedKpiQuery()
            ->toBase()
            ->distinct()
            ->pluck('kpis.user_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return User::query()
            ->withTrashed()
            ->whereKey(ApprovalScopeService::getAllSupervisorIds($ownerIds))
            ->orderBy('nama_lengkap')
            ->pluck('nama_lengkap', 'id')
            ->all();
    }

    /**
     * Periode (bulan) yang punya KPI di daftar aktor, terbaru dulu. Key: Y-m.
     *
     * @return array<string, string>
     */
    protected static function periodFilterOptions(): array
    {
        return static::listedKpiQuery()
            ->toBase()
            ->distinct()
            ->orderByDesc('kpis.date')
            ->pluck('kpis.date')
            ->mapWithKeys(function ($date): array {
                $month = Date::parse($date);

                return [$month->format('Y-m') => $month->translatedFormat('F Y')];
            })
            ->all();
    }

    /**
     * Subtask detail KPI hanya boleh diubah oleh user yang boleh mengubah KPI induknya.
     * $kpi: record form (KPI induk) agar tidak ada query per baris repeater; selain itu relasi detail.
     */
    protected static function canManageSubtasks(mixed $record, mixed $kpi = null): bool
    {
        $actor = Auth::user();

        if (! $actor instanceof User || ! $record instanceof KpiDetail) {
            return false;
        }

        if (! $kpi instanceof Kpi || (int) $kpi->getKey() !== (int) $record->kpi_id) {
            $kpi = $record->kpi;
        }

        return $kpi instanceof Kpi && $actor->can('update', $kpi);
    }

    /**
     * Kirim pengingat manual: khusus admin, dan pemilik KPI harus terlihat oleh admin tersebut.
     */
    protected static function canSendReminder(Kpi $record): bool
    {
        $actor = Auth::user();

        // Relasi user sudah di-eager-load di tabel: tanpa query area per baris.
        return DataAccessService::isAdmin($actor)
            && DataAccessService::canWriteForUser($actor, $record->ownerForAccessCheck());
    }

    /**
     * User yang terlihat oleh aktor: super admin semua; selain itu badan usaha yang diizinkan + tim + diri sendiri.
     *
     * @return Builder<User>
     */
    protected static function visibleUsersQuery(): Builder
    {
        return DataAccessService::scopeOwnedRecords(User::query(), Auth::user(), 'users.id');
    }

    protected static function resolveActiveReminderSetting(
        string $type,
        int $settingId,
    ): ?KpiReminderSetting {
        $setting = KpiReminderSetting::query()
            ->whereKey($settingId)
            ->where('type', $type)
            ->where('is_active', true)
            ->first();

        if ($setting) {
            return $setting;
        }

        Notification::make()
            ->title('Aturan Pengingat Tidak Valid')
            ->body('Aturan Pengisian KPI yang dipilih sudah tidak aktif atau tidak tersedia. Pilih ulang aturan pengingat.')
            ->danger()
            ->send();

        return null;
    }

    protected static function notifyManualReminderResult(
        User $user,
        array $sentChannels,
        array $failedChannels,
        array $skippedChannels,
    ): void {
        $sentLabel = implode(', ', $sentChannels);
        $problemLabels = [
            ...array_map(fn (string $channel): string => "{$channel} gagal", $failedChannels),
            ...$skippedChannels,
        ];
        $problemLabel = implode(', ', $problemLabels);

        if (($sentChannels !== []) && ($problemLabels !== [])) {
            Notification::make()
                ->title("Pengingat Terkirim Sebagian ke {$user->nama_lengkap}")
                ->body("Berhasil: {$sentLabel}. Tidak terkirim: {$problemLabel}.")
                ->warning()
                ->send();

            return;
        }

        if ($sentChannels !== []) {
            Notification::make()
                ->title("Pengingat Berhasil Terkirim ke {$user->nama_lengkap}")
                ->body("Saluran: {$sentLabel}.")
                ->success()
                ->send();

            return;
        }

        if ($failedChannels !== []) {
            Notification::make()
                ->title("Gagal Mengirim Pengingat ke {$user->nama_lengkap}")
                ->body("Tidak terkirim: {$problemLabel}.")
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Pengingat Tidak Dikirim')
            ->body($problemLabel !== ''
                ? "Tidak ada saluran yang dapat digunakan: {$problemLabel}."
                : 'Pilih setidaknya satu saluran pengiriman.')
            ->warning()
            ->send();
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKpis::route('/'),
            'create' => CreateKpi::route('/create'),
            'edit' => EditKpi::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with([
                'user.position',
                'kpi_category',
                'kpi_type',
                'kpi_detail.kpi_description',
            ]);

        $user = Auth::user();

        if (DataAccessService::hasGlobalAccess($user)) {
            return $query;
        }

        // Admin badan usaha tertentu: KPI karyawan di badan usaha yang diizinkan + tim + diri sendiri.
        // user.role (dan trashedUser.role untuk pemilik yang sudah dihapus) dimuat agar cek cakupan & akun
        // ADMIN pada aksi per baris tidak menambah query.
        if (DataAccessService::isAreaScopedAdmin($user)) {
            return DataAccessService::scopeOwnedRecords($query->with(DataAccessService::adminRelations('user', 'trashedUser')), $user, 'kpis.user_id');
        }

        $managedUserIds = ApprovalScopeService::getManagedUserIdsOneLevelDown((int) Auth::id());
        if ($managedUserIds === []) {
            return $query->whereIn('user_id', []);
        }

        return $query->whereIn('user_id', array_merge([Auth::id()], $managedUserIds));
    }
}
