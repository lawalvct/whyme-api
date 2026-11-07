<?php

namespace App\Filament\Resources\Listings;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Listings\Pages\ManageListings;
use App\Modules\Catalogue\Actions\ModerateListing;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Identity\Models\Admin;
use App\Modules\Media\Models\Upload;
use App\Modules\Media\Services\MediaUrls;
use App\Modules\Platform\Exceptions\ApiException;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The listing review queue (LST06, OPS02). Moderators see ContentGuard's flags,
 * then approve, reject or hide with a reason the seller sees; every decision is
 * audited through ModerateListing.
 */
class ListingResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'moderation.review';

    protected static ?string $model = Listing::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = 'Moderation';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = Listing::where('status', ListingStatus::PendingReview)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('title'),
                TextEntry::make('kind')->badge(),
                TextEntry::make('status')->badge(),
                TextEntry::make('moderation_flags')
                    ->label('ContentGuard flags')
                    ->badge()
                    ->color('warning')
                    ->placeholder('None'),
                ImageEntry::make('photo_previews')
                    ->label('Photos (check them for phone numbers, QR codes and watermarks)')
                    ->state(fn (Listing $record) => self::photoUrls($record, 'medium'))
                    ->imageHeight(220)
                    ->placeholder('No photos')
                    ->columnSpanFull(),
                TextEntry::make('description')->columnSpanFull(),
                TextEntry::make('availability_note')->placeholder('-'),
                TextEntry::make('price_kobo')
                    ->label('Price')
                    ->formatStateUsing(fn (?int $state) => $state === null ? '-' : '₦'.number_format($state / 100))
                    ->placeholder('-'),
                TextEntry::make('category.slug')->label('Category'),
                TextEntry::make('location.name')->label('Location'),
                TextEntry::make('seller.name')->label('Seller'),
                TextEntry::make('status_reason')->label('Reason given to seller')->placeholder('-'),
                TextEntry::make('submitted_at')->dateTime()->placeholder('-'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('submitted_at')
            ->modifyQueryUsing(fn ($query) => $query->with(['seller', 'photos']))
            ->columns([
                ImageColumn::make('photo_thumbs')
                    ->label('Photos')
                    ->state(fn (Listing $record) => self::photoUrls($record, 'thumb'))
                    ->imageHeight(40)
                    ->stacked()
                    ->limit(3)
                    ->limitedRemainingText(),
                TextColumn::make('title')->searchable()->limit(40),
                TextColumn::make('kind')->badge(),
                TextColumn::make('seller.name')->label('Seller')->searchable(['first_name', 'last_name']),
                TextColumn::make('status')->badge(),
                TextColumn::make('moderation_flags')->label('Flags')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('submitted_at')->label('Submitted')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(ListingStatus::cases())->mapWithKeys(fn (ListingStatus $s) => [$s->value => str($s->value)->replace('_', ' ')->ucfirst()->toString()])->all())
                    ->default(ListingStatus::PendingReview->value),
                SelectFilter::make('kind')->options(['product' => 'Product', 'service' => 'Service']),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('approve')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Listing $record) => $record->status === ListingStatus::PendingReview)
                    ->action(self::moderate(fn (ModerateListing $m, Listing $r, Admin $a) => $m->approve($r, $a), 'Listing published')),
                Action::make('reject')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->schema([self::reasonField()])
                    ->visible(fn (Listing $record) => $record->status === ListingStatus::PendingReview)
                    ->action(self::moderate(fn (ModerateListing $m, Listing $r, Admin $a, array $data) => $m->reject($r, $a, $data['reason']), 'Listing rejected')),
                Action::make('hide')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('danger')
                    ->schema([self::reasonField()])
                    ->visible(fn (Listing $record) => in_array($record->status, [ListingStatus::Published, ListingStatus::PendingReview], true))
                    ->action(self::moderate(fn (ModerateListing $m, Listing $r, Admin $a, array $data) => $m->hide($r, $a, $data['reason']), 'Listing hidden')),
                Action::make('restore')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->requiresConfirmation()
                    ->visible(fn (Listing $record) => $record->status === ListingStatus::Hidden)
                    ->action(self::moderate(fn (ModerateListing $m, Listing $r, Admin $a) => $m->restore($r, $a), 'Listing restored')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageListings::route('/'),
        ];
    }

    /**
     * Signed links to the private sizes: moderators see photos before they're public.
     *
     * @return list<string>
     */
    private static function photoUrls(Listing $listing, string $size): array
    {
        $urls = app(MediaUrls::class);

        return $listing->photos
            ->map(fn (Upload $photo) => $urls->signed($photo, $size))
            ->filter()
            ->values()
            ->all();
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')
            ->label('Reason (shown to the seller)')
            ->required()
            ->maxLength(500);
    }

    /**
     * Wraps a moderation call: runs it as the signed-in moderator and reports a
     * listing that changed meanwhile instead of failing silently.
     */
    private static function moderate(Closure $decision, string $done): Closure
    {
        return function (Listing $record, array $data = []) use ($decision, $done): void {
            try {
                $decision(app(ModerateListing::class), $record, auth('admin')->user(), $data);
                Notification::make()->title($done)->success()->send();
            } catch (ApiException $e) {
                Notification::make()
                    ->title($e->errorCode === 'photos_processing'
                        ? 'Some photos are still being prepared. Try again in a minute.'
                        : 'This listing changed meanwhile. Refresh and check it again.')
                    ->danger()
                    ->send();
            }
        };
    }
}
