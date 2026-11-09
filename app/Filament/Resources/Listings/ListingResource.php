<?php

namespace App\Filament\Resources\Listings;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Listings\Pages\ManageListings;
use App\Modules\Catalogue\Actions\ModerateListing;
use App\Modules\Catalogue\Actions\ReviewRefundPolicy;
use App\Modules\Catalogue\Enums\ListingStatus;
use App\Modules\Catalogue\Models\Listing;
use App\Modules\Catalogue\Models\RefundPolicy;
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
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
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
        $pending = Listing::where(fn (Builder $q) => self::waiting($q))->count();

        return $pending > 0 ? (string) $pending : null;
    }

    /**
     * In review, or live with a returns policy waiting for staff. A draft's policy waits until
     * the listing is submitted: buyers can't see either before then.
     */
    private static function waiting(Builder $query): void
    {
        $query->where('status', ListingStatus::PendingReview)
            ->orWhere(fn (Builder $live) => $live
                ->where('status', ListingStatus::Published)
                ->whereHas('refundPolicy', fn (Builder $p) => $p->where('state', RefundPolicy::PENDING)));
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
                TextEntry::make('returns_policy')
                    ->label("Seller's returns policy")
                    ->state(fn (Listing $record) => self::policyText($record))
                    ->placeholder('None declared: WHY ME standard protection only')
                    ->columnSpanFull(),
                TextEntry::make('refundPolicy.state')->label('Returns policy review')->badge()->placeholder('-'),
                TextEntry::make('refundPolicy.review_note')->label('Reason given for the policy')->placeholder('-'),
                TextEntry::make('submitted_at')->dateTime()->placeholder('-'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('submitted_at')
            ->modifyQueryUsing(fn ($query) => $query->with(['seller', 'photos', 'refundPolicy']))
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
                TextColumn::make('refundPolicy.state')
                    ->label('Returns policy')
                    ->badge()
                    ->color(fn (?string $state) => match ($state) {
                        RefundPolicy::PENDING => 'warning',
                        RefundPolicy::APPROVED => 'success',
                        RefundPolicy::REJECTED => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (Listing $record) => self::policyText($record))
                    ->placeholder('-'),
                TextColumn::make('submitted_at')->label('Submitted')->since()->sortable(),
            ])
            ->filters([
                Filter::make('waiting')
                    ->label('Waiting for review (listing or returns policy)')
                    ->default()
                    ->query(fn (Builder $query) => $query->where(fn (Builder $w) => self::waiting($w))),
                SelectFilter::make('status')
                    ->options(collect(ListingStatus::cases())->mapWithKeys(fn (ListingStatus $s) => [$s->value => str($s->value)->replace('_', ' ')->ucfirst()->toString()])->all()),
                SelectFilter::make('returns_policy')
                    ->label('Returns policy')
                    ->options([RefundPolicy::PENDING => 'Waiting', RefundPolicy::APPROVED => 'Approved', RefundPolicy::REJECTED => 'Rejected'])
                    ->query(fn (Builder $query, array $data) => $data['value'] ? $query->whereHas('refundPolicy', fn (Builder $p) => $p->where('state', $data['value'])) : $query),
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
                Action::make('approvePolicy')
                    ->label('Approve returns policy')
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color('success')
                    ->visible(fn (Listing $record) => $record->refundPolicy?->state === RefundPolicy::PENDING)
                    ->requiresConfirmation()
                    ->modalDescription(fn (Listing $record) => 'Buyers will see: '.self::policyText($record).'. Check it is fair and clear. It never removes WHY ME protection.')
                    ->action(fn (Listing $record) => self::reviewPolicy($record, fn (ReviewRefundPolicy $r, RefundPolicy $p, Admin $a) => $r->approve($p, $a, $p->version), 'Returns policy approved')),
                Action::make('rejectPolicy')
                    ->label('Reject returns policy')
                    ->icon(Heroicon::OutlinedNoSymbol)
                    ->color('danger')
                    ->visible(fn (Listing $record) => $record->refundPolicy?->state === RefundPolicy::PENDING)
                    ->schema([self::reasonField()])
                    ->action(fn (Listing $record, array $data) => self::reviewPolicy($record, fn (ReviewRefundPolicy $r, RefundPolicy $p, Admin $a) => $r->reject($p, $a, $p->version, $data['reason']), 'Returns policy rejected')),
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

    private static function policyText(Listing $listing): ?string
    {
        $policy = $listing->refundPolicy;
        if ($policy === null) {
            return null;
        }

        $text = $policy->accepts_returns ? "Returns accepted within {$policy->return_days} days" : 'No returns';

        return $policy->conditions ? "$text. {$policy->conditions}" : $text;
    }

    private static function reviewPolicy(Listing $listing, Closure $decision, string $done): void
    {
        $policy = $listing->refundPolicy;
        if ($policy === null) {
            return;
        }
        try {
            $decision(app(ReviewRefundPolicy::class), $policy, auth('admin')->user());
            Notification::make()->title($done)->success()->send();
        } catch (ApiException) {
            Notification::make()->title('The seller changed this policy meanwhile. Refresh and check it again.')->danger()->send();
        }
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
