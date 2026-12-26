<?php

declare(strict_types=1);

namespace Givanov95\LaravelAttachments\Tests\Feature;

use Givanov95\LaravelAttachments\Models\File;
use Givanov95\LaravelAttachments\Models\Image;
use Givanov95\LaravelAttachments\Tests\Support\AttachmentOwner;
use Givanov95\LaravelAttachments\Tests\Support\PolicylessOwner;
use Givanov95\LaravelAttachments\Tests\TestCase;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

class PruneAttachmentsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Relation::morphMap([], false);

        parent::tearDown();
    }

    public function test_prune_purges_old_trashed_attachments_and_keeps_recent_ones(): void
    {
        // Trashed long ago (must be pruned).
        Storage::disk('fake')->put('old.jpg', 'x');
        Storage::disk('fake')->put('old.pdf', 'x');
        $oldImage = Image::create([
            'original_name'  => 'old.jpg',
            'unique_name'    => 'old.jpg',
            'path'           => 'old.jpg',
            'imageable_type' => 'Stub',
            'imageable_id'   => 1,
        ]);
        $oldFile = File::create([
            'original_name' => 'old.pdf',
            'unique_name'   => 'old.pdf',
            'path'          => 'old.pdf',
            'fileable_type' => 'Stub',
            'fileable_id'   => 1,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-06-01 00:00:00'));
        $oldImage->delete();
        $oldFile->delete();

        // Trashed recently (must be kept).
        Storage::disk('fake')->put('new.jpg', 'y');
        $newImage = Image::create([
            'original_name'  => 'new.jpg',
            'unique_name'    => 'new.jpg',
            'path'           => 'new.jpg',
            'imageable_type' => 'Stub',
            'imageable_id'   => 1,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-08-04 00:00:00'));
        $newImage->delete();

        Carbon::setTestNow(Carbon::parse('2026-08-04 12:00:00'));

        $this->artisan('attachments:prune', ['--days' => 30])->assertSuccessful();

        // Old attachments (> 30 days trashed) are permanently gone, rows and files.
        $this->assertDatabaseMissing('images', ['id' => $oldImage->id]);
        $this->assertDatabaseMissing('files', ['id' => $oldFile->id]);
        Storage::disk('fake')->assertMissing('old.jpg');
        Storage::disk('fake')->assertMissing('old.pdf');

        // Recently trashed attachment survives, still recoverable.
        $this->assertSoftDeleted('images', ['id' => $newImage->id]);
        Storage::disk('fake')->assertExists('new.jpg');
    }

    public function test_prune_keeps_the_attachments_of_the_excepted_models(): void
    {
        // No parent row exists: what counts is the stored type.
        config(['attachments.prune_except' => [AttachmentOwner::class]]);
        $keptFile = $this->trashedFile('kept.pdf', AttachmentOwner::class);
        $keptImage = $this->trashedImage('kept.jpg', AttachmentOwner::class);
        $prunedFile = $this->trashedFile('pruned.pdf', PolicylessOwner::class);

        $this->artisan('attachments:prune', ['--days' => 30])
            ->expectsOutput('Pruned 1 file(s) and 0 image(s).')
            ->assertSuccessful();

        $this->assertSoftDeleted($keptFile);
        $this->assertSoftDeleted($keptImage);
        $this->assertModelMissing($prunedFile);
        Storage::disk('fake')->assertExists(['kept.pdf', 'kept.jpg']);
        Storage::disk('fake')->assertMissing('pruned.pdf');
    }

    public function test_an_excepted_model_is_kept_under_its_morph_alias_and_its_class_name(): void
    {
        Relation::morphMap(['owner' => AttachmentOwner::class]);
        config(['attachments.prune_except' => [AttachmentOwner::class]]);
        $alias = $this->trashedFile('alias.pdf', 'owner');
        $class = $this->trashedFile('class.pdf', AttachmentOwner::class);

        $this->artisan('attachments:prune', ['--days' => 30])->assertSuccessful();

        $this->assertSoftDeleted($alias);
        $this->assertSoftDeleted($class);
    }

    public function test_an_asterisk_keeps_the_attachments_of_every_model(): void
    {
        config(['attachments.prune_except' => ['*']]);
        $file = $this->trashedFile('file.pdf', AttachmentOwner::class);
        $image = $this->trashedImage('image.jpg', PolicylessOwner::class);

        $this->artisan('attachments:prune', ['--days' => 0])->assertSuccessful();

        $this->assertSoftDeleted($file);
        $this->assertSoftDeleted($image);
        Storage::disk('fake')->assertExists(['file.pdf', 'image.jpg']);
    }

    private function trashedFile(string $name, string $type): File
    {
        Storage::disk('fake')->put($name, 'x');
        $file = File::create([
            'original_name' => $name,
            'unique_name'   => $name,
            'path'          => $name,
            'fileable_type' => $type,
            'fileable_id'   => 1,
        ]);
        $file->forceFill(['deleted_at' => now()->subDays(60)])->save();

        return $file;
    }

    private function trashedImage(string $name, string $type): Image
    {
        Storage::disk('fake')->put($name, 'x');
        $image = Image::create([
            'original_name'  => $name,
            'unique_name'    => $name,
            'path'           => $name,
            'imageable_type' => $type,
            'imageable_id'   => 1,
        ]);
        $image->forceFill(['deleted_at' => now()->subDays(60)])->save();

        return $image;
    }
}
