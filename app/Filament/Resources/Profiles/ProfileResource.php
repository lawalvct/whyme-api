<?php

namespace App\Filament\Resources\Profiles;

use App\Filament\Concerns\RequiresStaffPermission;
use App\Filament\Resources\Profiles\Pages\ManageProfiles;
use App\Modules\Catalogue\Actions\ModerateProfile;
use App\Modules\Catalogue\Enums\ProfileStatus;
use App\Modules\Catalogue\Models\Profile;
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
 * The business and provider profile review queue (SAF06). Moderators check the
 * name, description and images for contact details, then approve, reject or
 * hide with a reason the owner sees; every decision is audited.
 */
class ProfileResource extends Resource
{
    use RequiresStaffPermission;

    protected static string $staffPermission = 'moderation.review';

    protected static ?string $model = Profile::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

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
        $pending = Profile::where('status', ProfileStatus::PendingReview)->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('display_name'),
                TextEntry::make('kind')->badge(),
                TextEntry::make('status')->badge(),
                TextEntry::make('moderation_flags')
                    ->label('ContentGuard flags')
                    ->badge()
                    ->color('warning')
                    ->placeholder('None'),
                ImageEntry::make('image_previews')
                    ->label('Logo and photos (check them for phone numbers, QR codes and watermarks)')
                    ->state(fn (Profile $record) => self::imageUrls($record, 'medium'))
                    ->imageHeight(200)
                    ->placeholder('No images')
                    ->columnSpanFull(),
                TextEntry::make('about')->columnSpanFull()->placeholder('-'),
                TextEntry::make('rate_note')->label('Rates')->placeholder('-'),
                TextEntry::make('availability_note')->placeholder('-'),
                TextEntry::make('years_experience')->placeholder('-'),
                TextEntry::make('category.slug')->label('Category'),
                TextEntry::make('location.name')->label('Location'),
                TextEntry::make('user.name')->label('Owner'),
                TextEntry::make('status_reason')->label('Reason given to the owner')->placeholder('-'),
                TextEntry::make('submitted_at')->dateTime()->placeholder('-'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('submitted_at')
            ->modifyQueryUsing(fn ($query) => $query->with(['user', 'media']))
            ->columns([
                ImageColumn::make('image_thumbs')
                    ->label('Images')
                    ->state(fn (Profile $record) => self::imageUrls($record, 'thumb'))
                    ->imageHeight(40)
                    ->stacked()
                    ->limit(3)
                    ->limitedRemainingText(),
                TextColumn::make('display_name')->label('Name')->searchable()->limit(40),
                TextColumn::make('kind')->badge(),
                TextColumn::make('user.name')->label('Owner')->searchable(['first_name', 'last_name']),
                TextColumn::make('status')->badge(),
                TextColumn::make('moderation_flags')->label('Flags')->badge()->color('warning')->placeholder('-'),
                TextColumn::make('submitted_at')->label('Submitted')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(collect(ProfileStatus::cases())->mapWithKeys(fn (ProfileStatus $s) => [$s->value => str($s->value)->replace('_', ' ')->ucfirst()->toString()])->all())
                    ->default(ProfileStatus::PendingReview->value),
                SelectFilter::make('kind')->options(['business' => 'Business', 'provider' => 'Provider']),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('approve')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->color('success')
                    ->requiresConfirmation()
                    ->visible(fn (Profile $record) => $record->status === ProfileStatus::PendingReview)
                    ->action(self::moderate(fn (ModerateProfile $m, Profile $r, Admin $a) => $m->approve($r, $a), 'Profile published')),
                Action::make('reject')
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->schema([self::reasonField()])
                    ->visible(fn (Profile $record) => $record->status === ProfileStatus::PendingReview)
                    ->action(self::moderate(fn (ModerateProfile $m, Profile $r, Admin $a, array $data) => $m->reject($r, $a, $data['reason']), 'Profile rejected')),
                Action::make('hide')
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('danger')
                    ->schema([self::reasonField()])
                    ->visible(fn (Profile $record) => in_array($record->status, [ProfileStatus::Published, ProfileStatus::PendingReview], true))
                    ->action(self::moderate(fn (ModerateProfile $m, Profile $r, Admin $a, array $data) => $m->hide($r, $a, $data['reason']), 'Profile hidden')),
                Action::make('restore')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->requiresConfirmation()
                    ->visible(fn (Profile $record) => $record->status === ProfileStatus::Hidden)
                    ->action(self::moderate(fn (ModerateProfile $m, Profile $r, Admin $a) => $m->restore($r, $a), 'Profile restored')),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageProfiles::route('/'),
        ];
    }

    /**
     * Signed links to the private sizes, logo first: moderators see images
     * before they're public.
     *
     * @return list<string>
     */
    private static function imageUrls(Profile $profile, string $size): array
    {
        $urls = MediaUrls::make();

        return $profile->media
            ->sortBy(fn (Upload $upload) => $upload->pivot->collection === 'logo' ? 0 : 1)
            ->map(fn (Upload $upload) => $urls->signed($upload, $size))
            ->filter()
            ->values()
            ->all();
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')
            ->label('Reason (shown to the owner)')
            ->required()
            ->maxLength(500);
    }

    /**
     * Runs a decision as the signed-in moderator and reports a profile that
     * changed meanwhile instead of failing silently.
     */
    private static function moderate(Closure $decision, string $done): Closure
    {
        return function (Profile $record, array $data = []) use ($decision, $done): void {
            try {
                $decision(app(ModerateProfile::class), $record, auth('admin')->user(), $data);
                Notification::make()->title($done)->success()->send();
            } catch (ApiException $e) {
                Notification::make()
                    ->title($e->errorCode === 'photos_processing'
                        ? 'Some images are still being prepared. Try again in a minute.'
                        : 'This profile changed meanwhile. Refresh and check it again.')
                    ->danger()
                    ->send();
            }
        };
    }
}
