<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The queue workers run as root and php-fpm as www-data: a directory the worker creates must stay traversable by the API. */
final class LocalDiskDirectoryModeTest extends TestCase
{
    public function test_a_directory_created_through_the_local_disk_is_traversable_by_other_users(): void
    {
        $root = sys_get_temp_dir().'/hrms-disk-'.bin2hex(random_bytes(4));
        $disk = Storage::build([...config('filesystems.disks.local'), 'root' => $root]);

        $disk->put('hr-forms/payslip-bundles/p1/a.pdf', '%PDF-');

        foreach (['hr-forms', 'hr-forms/payslip-bundles', 'hr-forms/payslip-bundles/p1'] as $dir) {
            $this->assertSame('0755', substr(sprintf('%04o', fileperms("{$root}/{$dir}")), -4), $dir);
        }
        $this->assertSame('0644', substr(sprintf('%04o', fileperms("{$root}/hr-forms/payslip-bundles/p1/a.pdf")), -4));

        exec('rm -rf '.escapeshellarg($root));
    }
}
