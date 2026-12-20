<?php

namespace App\Filament\Resources;

use App\Filament\Resources\WhatsappMessageResource\Pages;
use App\Models\WhatsappMessage;
use Filament\Infolists\Components\Grid;
use Filament\Infolists\Components\Group;
use Filament\Infolists\Components\ViewEntry;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class WhatsappMessageResource extends Resource
{
    protected static ?string $model = WhatsappMessage::class;

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?int $navigationSort = 4;

    public const TYPES = ['text', 'voice', 'image'];

    public const STATUSES = ['received', 'processing', 'needs_review', 'approved', 'edited', 'rejected', 'completed', 'failed'];

    public const CLASSIFICATIONS = ['update', 'warning', 'action_required', 'inquiry', 'complaint', 'note', 'report'];

    /**
     * Tenant isolation lives on the base query so it protects the list AND the
     * detail page — a record from another company can never be opened by ID.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('company_id', Auth::user()->company_id)
            ->whereNotNull('company_id');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->where('status', 'needs_review')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('received_at', 'desc')
            ->poll('15s')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['media', 'user', 'contact', 'project']))
            ->columns([
                TextColumn::make('index')->rowIndex()->label(__('backend.row_number')),

                ImageColumn::make('thumb')
                    ->label('')
                    ->state(fn (WhatsappMessage $record): ?string => $record->type === 'image' ? $record->media->firstWhere('type', 'image')?->url() : null)
                    ->height(46)
                    ->width(46)
                    ->extraImgAttributes(['loading' => 'lazy', 'style' => 'border-radius: 10px; object-fit: cover; box-shadow: 0 1px 3px rgba(0,0,0,.15);']),

                TextColumn::make('sender')
                    ->label(__('backend.wa_sender'))
                    ->state(fn (WhatsappMessage $record): string => trim((string) $record->user?->name) ?: __('backend.wa_unknown_sender'))
                    ->description(fn (WhatsappMessage $record): ?string => $record->contact?->phone_number)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('contact', fn (Builder $q) => $q->where('phone_number', 'like', "%{$search}%")))
                    ->extraAttributes(['dir' => 'auto']),

                TextColumn::make('type')
                    ->label(__('backend.wa_type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('backend.wa_type_'.$state))
                    ->icon(fn (string $state): string => match ($state) {
                        'voice' => 'heroicon-o-microphone',
                        'image' => 'heroicon-o-photo',
                        default => 'heroicon-o-chat-bubble-bottom-center-text',
                    })
                    ->color('gray'),

                TextColumn::make('preview')
                    ->label(__('backend.wa_preview'))
                    ->state(fn (WhatsappMessage $record): ?string => $record->original_text ?: $record->transcript_text)
                    ->placeholder(fn (WhatsappMessage $record): string => $record->type === 'voice' ? __('backend.wa_pending_transcript') : '—')
                    ->limit(70)
                    ->wrap()
                    ->extraAttributes(fn (WhatsappMessage $record): array => ['dir' => static::textDirection($record->original_text ?: $record->transcript_text)]),

                TextColumn::make('project.name')
                    ->label(__('backend.project'))
                    ->placeholder('—'),

                TextColumn::make('classification')
                    ->label(__('backend.wa_classification'))
                    ->badge()
                    ->state(fn (WhatsappMessage $record): ?string => $record->classification ?: static::controlKind($record))
                    ->formatStateUsing(fn (?string $state): ?string => $state ? __('backend.wa_class_'.$state) : null)
                    ->placeholder('—')
                    ->color(fn (?string $state): string => in_array($state, ['project_choice', 'project_change'], true) ? 'gray' : 'info'),

                TextColumn::make('status')
                    ->label(__('backend.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('backend.wa_status_'.$state))
                    ->color(fn (string $state): string => static::statusColor($state))
                    ->sortable(),

                TextColumn::make('received_at')
                    ->label(__('backend.wa_received_at'))
                    ->dateTime('d M Y - H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label(__('backend.wa_type'))
                    ->options(fn (): array => collect(self::TYPES)->mapWithKeys(fn (string $t): array => [$t => __('backend.wa_type_'.$t)])->all()),

                SelectFilter::make('status')
                    ->label(__('backend.status'))
                    ->options(fn (): array => collect(self::STATUSES)->mapWithKeys(fn (string $s): array => [$s => __('backend.wa_status_'.$s)])->all()),

                SelectFilter::make('classification')
                    ->label(__('backend.wa_classification'))
                    ->options(fn (): array => collect(self::CLASSIFICATIONS)->mapWithKeys(fn (string $c): array => [$c => __('backend.wa_class_'.$c)])->all()),

                SelectFilter::make('project_id')
                    ->label(__('backend.project'))
                    ->relationship('project', 'name', fn (Builder $query): Builder => $query->where('company_id', Auth::user()->company_id)),

                Filter::make('received_at')
                    ->label(__('backend.wa_received_at'))
                    ->form([
                        \Filament\Forms\Components\DatePicker::make('from')->label(__('backend.date').' ↓'),
                        \Filament\Forms\Components\DatePicker::make('until')->label(__('backend.date').' ↑'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $q, string $date): Builder => $q->whereDate('received_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date): Builder => $q->whereDate('received_at', '<=', $date))),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
            ])
            ->emptyStateHeading(__('backend.wa_empty_heading'))
            ->emptyStateDescription(__('backend.wa_empty_description'))
            ->emptyStateIcon('heroicon-o-chat-bubble-left-right');
    }

    /**
     * Direction of a message's text in the list. The first letter decides, like dir="auto", but a text
     * with no letters at all (a project number such as "1" or "٢") follows the page language instead of
     * defaulting to left-to-right, so it lines up on the right with the rest in Arabic.
     */
    public static function textDirection(?string $text): string
    {
        if (preg_match('/\p{L}/u', (string) $text, $first)) {
            return preg_match('/\p{Arabic}/u', $first[0]) ? 'rtl' : 'ltr';
        }

        return app()->getLocale() === 'ar' ? 'rtl' : 'ltr';
    }

    /**
     * The WhatsApp service answers some messages itself and never sends them to the AI: the number a
     * person types to pick a project ("1", "٢") and the "change project" command. They have no AI
     * classification, so give them a clear label of their own instead of an empty dash.
     *
     * @return 'project_choice'|'project_change'|null
     */
    public static function controlKind(WhatsappMessage $record): ?string
    {
        $text = trim((string) $record->original_text);

        if ($record->type !== 'text' || $record->classification !== null || $text === '') {
            return null;
        }

        $latin = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);

        if (preg_match('/^\d{1,3}$/', $latin)) {
            return 'project_choice';
        }

        if (preg_match('/^(?:(?:تغيير|تبديل|غير|بدل|نغير)\s+(?:ال)?مشروع|(?:change|switch)\s+(?:the\s+)?project)(?:\s+(?:رقم|الى|to|no|number))?(?:\s+\d{1,3})?$/ui', $latin)) {
            return 'project_change';
        }

        return null;
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Grid::make(['default' => 1, 'lg' => 3])->schema([
                Group::make([
                    ViewEntry::make('conversation')
                        ->view('filament.infolists.whatsapp-conversation')
                        ->columnSpanFull(),
                    ViewEntry::make('extracted')
                        ->view('filament.infolists.whatsapp-extracted')
                        ->columnSpanFull()
                        ->visible(fn (WhatsappMessage $record): bool => filled($record->extracted_fields)),
                ])->columnSpan(['lg' => 2]),

                Group::make([
                    ViewEntry::make('summary')
                        ->view('filament.infolists.whatsapp-summary')
                        ->columnSpanFull(),
                ])->columnSpan(['lg' => 1]),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListWhatsappMessages::route('/'),
            'view' => Pages\ViewWhatsappMessage::route('/{record}'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('backend.wa_menu');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('backend.projects');
    }

    public static function getBreadcrumb(): string
    {
        return __('backend.wa_menu');
    }

    public static function getModelLabel(): string
    {
        return __('backend.wa_message');
    }

    public static function getPluralLabel(): ?string
    {
        return __('backend.wa_menu');
    }

    public static function canAccess(): bool
    {
        $role = Auth::user()->role;

        return (bool) ($role?->can_read_whatsapp_updates || $role?->can_write_whatsapp_updates || $role?->can_edit_whatsapp_updates);
    }

    public static function canView(Model $record): bool
    {
        return (bool) Auth::user()->role?->can_read_whatsapp_updates;
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            'processing', 'edited' => 'info',
            'needs_review' => 'warning',
            'approved', 'completed' => 'success',
            'rejected', 'failed' => 'danger',
            default => 'gray',
        };
    }
}
