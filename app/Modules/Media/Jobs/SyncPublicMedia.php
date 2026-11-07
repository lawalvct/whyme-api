<?php

namespace App\Modules\Media\Jobs;

use App\Modules\Media\Contracts\HasPublicMedia;
use App\Modules\Media\Services\MediaUrls;
use App\Modules\Media\Services\PublicMedia;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Storage;

/**
 * Publishes or withdraws an owner's images after its status or gallery changed.
 * Runs after the commit, and one at a time per owner, so it always acts on the
 * latest saved state.
 */
class SyncPublicMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    public function __construct(public readonly string $type, public readonly string $id)
    {
        $this->onQueue('media');
    }

    /**
     * Queue a sync for this owner once the current transaction commits.
     */
    public static function after(Model&HasPublicMedia $owner): void
    {
        self::dispatch($owner->getMorphClass(), (string) $owner->getKey())->afterCommit();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("{$this->type}:{$this->id}"))->releaseAfter(5)->expireAfter(120)];
    }

    public function handle(PublicMedia $publisher): void
    {
        /** @var class-string<Model>|null $class */
        $class = Relation::getMorphedModel($this->type);
        $query = $class ? $class::query() : null;
        if ($class && in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query = $class::withTrashed();
        }

        $owner = $query?->find($this->id);

        if (! $owner instanceof HasPublicMedia) {
            Storage::disk(MediaUrls::PUBLIC_DISK)->deleteDirectory(PublicMedia::directory($this->type, $this->id));

            return;
        }

        $publisher->sync($owner);
    }
}
