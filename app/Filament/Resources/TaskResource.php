<?php

namespace App\Filament\Resources;

use App\Enums\TaskCategory;
use App\Filament\Resources\TaskResource\Pages;
use App\Models\Task;
use App\Models\Employee;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class TaskResource extends Resource
{
    protected static ?string $model = Task::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?string $navigationLabel = 'Kalender Pekerjaan';
    protected static ?string $navigationGroup = 'HR';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Card::make()->schema([
                    Forms\Components\TextInput::make('title')
                        ->label('Judul Pekerjaan')
                        ->required()
                        ->maxLength(255),
                    Forms\Components\Textarea::make('description')
                        ->label('Deskripsi')
                        ->rows(3),
                    Forms\Components\Select::make('category')
                        ->label('Kategori')
                        ->options(TaskCategory::options())
                        ->required()
                        ->searchable(),
                    Forms\Components\DatePicker::make('start_date')
                        ->label('Tanggal Mulai')
                        ->required()
                        ->default(now()),
                    Forms\Components\DatePicker::make('end_date')
                        ->label('Tanggal Selesai')
                        ->required()
                        ->default(now())
                        ->afterOrEqual('start_date'),
                    Forms\Components\Select::make('employees')
                        ->label('Assign ke Karyawan')
                        ->multiple()
                        ->relationship('employees', 'name')
                        ->searchable()
                        ->preload()
                        ->required(),
                    Forms\Components\Select::make('status')
                        ->label('Status')
                        ->options([
                            'pending' => 'Pending',
                            'in_progress' => 'In Progress',
                            'completed' => 'Completed',
                            'cancelled' => 'Cancelled',
                            'failed' => 'Failed',
                            'late' => 'Late',
                        ])
                        ->default('pending')
                        ->required(),
                ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->label('Judul')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('category')
                    ->label('Kategori')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state instanceof TaskCategory ? $state->label() : ($state ?? '-'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('employees.name')
                    ->label('Karyawan')
                    ->badge()
                    ->separator(','),
                Tables\Columns\TextColumn::make('start_date')
                    ->label('Mulai')
                    ->date()
                    ->sortable(),
                Tables\Columns\TextColumn::make('end_date')
                    ->label('Selesai')
                    ->date()
                    ->sortable(),
                Tables\Columns\BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'warning' => 'pending',
                        'info' => 'in_progress',
                        'success' => 'completed',
                        'danger' => ['cancelled', 'late'],
                        'gray' => 'failed',
                    ]),
                Tables\Columns\IconColumn::make('is_self_assigned')
                    ->label('Self Assigned')
                    ->boolean(),
                Tables\Columns\TextColumn::make('proof_images')
                    ->label('Bukti Pekerjaan')
                    ->getStateUsing(function (Task $record) {
                        $images = $record->proof_images ?? [];
                        return is_array($images) && count($images) > 0 ? count($images) . ' foto' : '-';
                    })
                    ->badge()
                    ->color(fn ($state) => $state !== '-' ? 'success' : 'gray'),
            ])
            ->filters([
                Tables\Filters\Filter::make('overdue')
                    ->label('Lewat tenggat')
                    ->query(fn (Builder $query) => $query->overdue()),
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'pending' => 'Pending',
                        'in_progress' => 'In Progress',
                        'completed' => 'Completed',
                        'cancelled' => 'Cancelled',
                    ]),
                Tables\Filters\SelectFilter::make('category')
                    ->label('Kategori')
                    ->options(TaskCategory::options()),
                Tables\Filters\SelectFilter::make('employees')
                    ->label('Karyawan')
                    ->relationship('employees', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->defaultSort('created_at', 'desc')
            ->actions([
                Tables\Actions\Action::make('viewProof')
                    ->label('Lihat Bukti')
                    ->icon('heroicon-o-photo')
                    ->color('info')
                    ->modalHeading(fn (Task $record) => 'Bukti Pekerjaan: ' . $record->title)
                    ->modalContent(function (Task $record) {
                        $record->load(['employees' => function($query) {
                            $query->withPivot('proof_images', 'notes', 'proof_uploaded_at');
                        }]);
                        return view('filament.infolists.components.task-employee-proof-modal', [
                            'employees' => $record->employees,
                        ]);
                    })
                    ->modalWidth('4xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->visible(fn (Task $record) => $record->employees()->count() > 0),
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\Section::make('Informasi Pekerjaan')
                    ->schema([
                        Infolists\Components\TextEntry::make('title')
                            ->label('Judul Pekerjaan'),
                        Infolists\Components\TextEntry::make('description')
                            ->label('Deskripsi')
                            ->columnSpanFull(),
                        Infolists\Components\TextEntry::make('category')
                            ->label('Kategori')
                            ->badge()
                            ->formatStateUsing(fn ($state) => $state instanceof TaskCategory ? $state->label() : ($state ?? '-')),
                        Infolists\Components\TextEntry::make('employees.name')
                            ->label('Karyawan')
                            ->badge()
                            ->separator(','),
                        Infolists\Components\TextEntry::make('start_date')
                            ->label('Tanggal Mulai')
                            ->date(),
                        Infolists\Components\TextEntry::make('end_date')
                            ->label('Tanggal Selesai')
                            ->date(),
                        Infolists\Components\TextEntry::make('status')
                            ->label('Status')
                            ->badge()
                            ->color(fn ($state) => match($state) {
                                'pending' => 'warning',
                                'in_progress' => 'info',
                                'completed' => 'success',
                                'cancelled' => 'danger',
                                default => 'gray',
                            }),
                        Infolists\Components\IconEntry::make('is_self_assigned')
                            ->label('Self Assigned')
                            ->boolean(),
                        Infolists\Components\TextEntry::make('notes')
                            ->label('Catatan')
                            ->columnSpanFull()
                            ->visible(fn ($record) => !empty($record->notes)),
                    ])->columns(2),
                Infolists\Components\Section::make('Bukti Pekerjaan per Karyawan')
                    ->schema([
                        Infolists\Components\ViewEntry::make('employee_proof')
                            ->label('')
                            ->view('filament.infolists.components.task-employee-proof')
                            ->viewData(function (Task $record) {
                                $record->load(['employees' => function($query) {
                                    $query->withPivot('proof_images', 'notes', 'proof_uploaded_at');
                                }]);
                                return [
                                    'employees' => $record->employees,
                                ];
                            })
                            ->columnSpanFull(),
                    ])
                    ->visible(fn (Task $record) => $record->employees()->count() > 0),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTasks::route('/'),
            'create' => Pages\CreateTask::route('/create'),
            'edit' => Pages\EditTask::route('/{record}/edit'),
            'calendar' => Pages\TaskCalendar::route('/calendar'),
        ];
    }
}
