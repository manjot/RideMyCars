<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DisputeResource\Pages;
use App\Models\Dispute;
use App\Services\CommissionReportService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class DisputeResource extends Resource
{
    protected static ?string $model = Dispute::class;

    protected static ?string $navigationIcon = 'heroicon-o-scale';
    protected static ?string $navigationGroup = 'Legal & Compliance';
    protected static ?string $navigationLabel = 'Disputes & Claims';
    protected static ?int $navigationSort = 1;

    public static function form(Form $form): Form
    {
        Dispute::ensureSupportColumnsExist();

        return $form
            ->schema([
                Forms\Components\Section::make('Submission & Reporter Details')
                    ->schema([
                        Forms\Components\TextInput::make('dispute_code')
                            ->label('Dispute / Ticket Ref')
                            ->disabled(),
                        Forms\Components\Select::make('user_id')
                            ->relationship('user', 'name')
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->label('Registered User'),
                        Forms\Components\Select::make('reporter_role')
                            ->label('Submitted By Role')
                            ->options([
                                'rider' => 'Rider / Customer',
                                'driver' => 'Driver',
                                'chauffeur' => 'Chauffeur',
                                'dispatcher' => 'Dispatcher / Courier',
                                'guest' => 'Website Visitor / Guest',
                            ])
                            ->default('rider'),
                        Forms\Components\Select::make('service_type')
                            ->options([
                                'ride' => 'On-Demand Ride',
                                'rental' => 'Vehicle Rental',
                                'chauffeur' => 'Chauffeur / Driver Hiring',
                                'delivery' => 'Package Delivery',
                                'payment' => 'Payment & Billing',
                                'safety' => 'Safety & Conduct',
                                'account' => 'Account / Verification',
                                'feedback' => 'General Feedback / Support',
                                'other' => 'Other / General Inquiry',
                            ])
                            ->required(),
                        Forms\Components\TextInput::make('booking_reference')
                            ->label('Trip / Booking Ref Code'),
                        Forms\Components\TextInput::make('category')
                            ->required(),
                        Forms\Components\TextInput::make('subject')
                            ->label('Subject / Summary')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Forms\Components\TextInput::make('contact_email')
                            ->email()
                            ->nullable(),
                        Forms\Components\TextInput::make('contact_phone'),
                        Forms\Components\Toggle::make('is_within_72h')
                            ->label('Submitted Within 72-Hour Contractual Window'),
                        Forms\Components\DateTimePicker::make('event_completed_at')
                            ->label('Event Completed Date'),
                        Forms\Components\DateTimePicker::make('deadline_at')
                            ->label('72h Window Deadline'),
                    ])->columns(2),

                Forms\Components\Section::make('Statement & Evidence')
                    ->schema([
                        Forms\Components\Textarea::make('description')
                            ->label('Challenge / Feedback / Claim Details')
                            ->rows(4)
                            ->columnSpanFull(),
                        Forms\Components\FileUpload::make('evidence_photo_url')
                            ->label('Supporting Evidence Photo')
                            ->image()
                            ->disk('public')
                            ->directory('disputes/evidence')
                            ->columnSpanFull(),
                    ]),

                Forms\Components\Section::make('Administrative Action & Resolution')
                    ->schema([
                        Forms\Components\Select::make('status')
                            ->options([
                                'open' => 'Open',
                                'submitted' => 'Submitted',
                                'under_review' => 'Under Review',
                                'awaiting_info' => 'Awaiting Information',
                                'awaiting_customer' => 'Awaiting Customer',
                                'resolved' => 'Resolved',
                                'rejected' => 'Rejected',
                                'closed' => 'Closed',
                            ])
                            ->required()
                            ->default('submitted'),
                        Forms\Components\DateTimePicker::make('resolved_at'),
                        Forms\Components\Textarea::make('admin_response')
                            ->label('Response Sent to Rider / Driver (Visible in App)')
                            ->helperText('Saving a response or changing status automatically sends a notification to the user.')
                            ->rows(3)
                            ->columnSpanFull(),
                        Forms\Components\Textarea::make('admin_notes')
                            ->label('Internal Administrative Notes (Staff Only)')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])->columns(2),
            ]);
    }

    public static function table(Table $table): Table
    {
        Dispute::ensureSupportColumnsExist();

        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('dispute_code')
                    ->label('Code')
                    ->searchable()
                    ->sortable()
                    ->fontFamily('mono')
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('user.name')
                    ->label('User')
                    ->getStateUsing(fn (Dispute $record): string => $record->reporter_display_name)
                    ->description(fn (Dispute $record): ?string => $record->contact_phone ?: $record->contact_email)
                    ->searchable(['contact_email', 'contact_phone']),
                Tables\Columns\TextColumn::make('reporter_role')
                    ->label('Role')
                    ->badge()
                    ->getStateUsing(fn (Dispute $record): string => ucfirst($record->reporter_role ?: ($record->user?->role === 'driver' ? 'driver' : 'rider')))
                    ->color(fn (string $state): string => match (strtolower($state)) {
                        'driver', 'chauffeur' => 'warning',
                        'rider', 'customer' => 'info',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('service_type')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'ride' => 'info',
                        'rental' => 'success',
                        'chauffeur' => 'warning',
                        'delivery' => 'primary',
                        'safety' => 'danger',
                        'feedback' => 'success',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('booking_reference')
                    ->label('Ref')
                    ->placeholder('—')
                    ->searchable(),
                Tables\Columns\TextColumn::make('category')
                    ->label('Category / Subject')
                    ->description(fn (Dispute $record): ?string => $record->subject && $record->subject !== $record->category ? $record->subject : null)
                    ->searchable(),
                Tables\Columns\IconColumn::make('is_within_72h')
                    ->label('Within 72h')
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-exclamation-triangle')
                    ->trueColor('success')
                    ->falseColor('warning'),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'open', 'submitted' => 'info',
                        'under_review' => 'primary',
                        'awaiting_info', 'awaiting_customer' => 'warning',
                        'resolved' => 'success',
                        'rejected' => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Submitted (GMT)')
                    ->formatStateUsing(fn ($state) => CommissionReportService::formatGhanaDateTime($state))
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options([
                        'open' => 'Open',
                        'submitted' => 'Submitted',
                        'under_review' => 'Under Review',
                        'awaiting_info' => 'Awaiting Information',
                        'awaiting_customer' => 'Awaiting Customer',
                        'resolved' => 'Resolved',
                        'rejected' => 'Rejected',
                        'closed' => 'Closed',
                    ]),
                Tables\Filters\SelectFilter::make('reporter_role')
                    ->label('Submitted By')
                    ->options([
                        'rider' => 'Rider',
                        'driver' => 'Driver',
                        'chauffeur' => 'Chauffeur',
                        'guest' => 'Website / Guest',
                    ]),
                Tables\Filters\SelectFilter::make('service_type')
                    ->options([
                        'ride' => 'Ride Hailing',
                        'rental' => 'Vehicle Rental',
                        'chauffeur' => 'Chauffeur / Driver',
                        'delivery' => 'Package Delivery',
                        'payment' => 'Payment & Billing',
                        'safety' => 'Safety & Conduct',
                        'account' => 'Account / Verification',
                        'feedback' => 'General Feedback',
                        'other' => 'Other',
                    ]),
                Tables\Filters\TernaryFilter::make('is_within_72h')
                    ->label('Within 72h Window'),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDisputes::route('/'),
            'create' => Pages\CreateDispute::route('/create'),
            'edit' => Pages\EditDispute::route('/{record}/edit'),
        ];
    }
}
