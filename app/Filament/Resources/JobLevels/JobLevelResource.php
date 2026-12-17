<?php

namespace App\Filament\Resources\JobLevels;

use App\Filament\Resources\JobLevels\Pages\ManageJobLevels;
use App\Models\JobLevel;
use App\Models\User;
use App\Services\DataAccessService;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class JobLevelResource extends Resource
{
    protected static ?string $model = JobLevel::class;

    /** URL admin tetap /roles seperti sebelum model diganti nama dari Role. */
    protected static ?string $slug = 'roles';

    protected static ?string $modelLabel = 'Jabatan';

    protected static ?string $pluralModelLabel = 'Jabatan';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('Nama Role')
                    ->required()
                    // Mengganti nama Jabatan ADMIN mencabut ADMIN dari semua pemegangnya.
                    ->rule(fn (?JobLevel $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if ($record && $value !== User::ROLE_ADMIN && DataAccessService::isLastGlobalAdminJobLevel($record)) {
                            $fail(DataAccessService::LAST_GLOBAL_ADMIN_MESSAGE);
                        }
                    })
                    ->maxLength(255),

                TextInput::make('level')
                    ->label('Level Hirarki (Grade)')
                    ->helperText('Label grade jabatan. Tidak memilih atasan dan tidak mengubah scope approval. Staff=10, TL=20, SPV=30, Manager=40, Chief=50, BOD=60, Admin=100.')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(10)
                    ->required(),

                Toggle::make('requires_approval')
                    ->label('Wajib Approval')
                    ->helperText('Aktifkan jika pengguna dengan role ini memerlukan persetujuan (approval) atasan.')
                    ->default(false),
            ])
            ->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nama Role')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('level')
                    ->label('Level')
                    ->sortable(),

                IconColumn::make('requires_approval')
                    ->label('Wajib Approval')
                    ->boolean()
                    ->sortable(),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make()
                    ->slideOver()
                    ->modalWidth('md'),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Periksa policy per Jabatan: Jabatan ADMIN terakhir tidak ikut terhapus. Dua Jabatan ADMIN yang
                    // masing-masing memegang super admin lolos satu per satu, jadi pilihan utuhnya diperiksa lagi.
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords()
                        ->before(function (DeleteBulkAction $action, Collection $records): void {
                            if (! DataAccessService::wouldLeaveNoGlobalAdminJobLevel($records)) {
                                return;
                            }

                            Notification::make()
                                ->title(DataAccessService::LAST_GLOBAL_ADMIN_MESSAGE)
                                ->danger()
                                ->send();

                            $action->cancel();
                        }),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageJobLevels::route('/'),
        ];
    }
}
