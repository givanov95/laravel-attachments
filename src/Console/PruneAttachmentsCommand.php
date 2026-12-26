<?php

declare(strict_types=1);

namespace Givanov95\LaravelAttachments\Console;

use Givanov95\LaravelAttachments\Models\Attachment;
use Givanov95\LaravelAttachments\Models\File;
use Givanov95\LaravelAttachments\Models\Image;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

class PruneAttachmentsCommand extends Command
{
    protected $signature = 'attachments:prune {--days= : Permanently delete trashed attachments older than this many days}';

    protected $description = 'Permanently delete soft-deleted files/images (and their physical files) older than the retention period.';

    public function handle(): int
    {
        $days = $this->option('days') !== null
            ? (int) $this->option('days')
            : (int) config('attachments.prune_days', 30);

        $kept = $this->keptTypes();

        if (in_array('*', $kept, true)) {
            $this->info('Nothing pruned: attachments.prune_except keeps the attachments of every model.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days);

        // forceDelete() fires each model's `forceDeleted` hook, which removes the
        // physical file from disk.
        $pruned = [];

        foreach ([File::class, Image::class] as $model) {
            // By the stored type, not the parent: the parent itself may be gone.
            $trashed = $model::onlyTrashed()
                ->where('deleted_at', '<', $cutoff)
                ->whereNotIn((new $model())->morphName().'_type', $kept)
                ->get();
            $trashed->each(fn (Attachment $attachment) => $attachment->forceDelete());
            $pruned[$model] = $trashed->count();
        }

        $this->info(sprintf('Pruned %d file(s) and %d image(s).', $pruned[File::class], $pruned[Image::class]));

        return self::SUCCESS;
    }

    /**
     * The values of `prune_except` as they may be stored in the type column: as given, and for a
     * model class its morph alias as well, so rows from before a morph map are kept too.
     *
     * @return list<string>
     */
    private function keptTypes(): array
    {
        $types = [];

        foreach ((array) config('attachments.prune_except', []) as $type) {
            $types[] = $type;

            if (is_subclass_of($type, Model::class)) {
                $types[] = (new $type())->getMorphClass();
            }
        }

        return array_values(array_unique($types));
    }
}
