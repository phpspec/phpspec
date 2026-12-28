<?php

use PhpSpec\RealFilesystem;

describe(RealFilesystem::class, function() {

    it("checks file existence", function() {
        $fs = new RealFilesystem();
        expect($fs->exists(__FILE__))->toBe(true)
            ->and($fs->exists('/nonexistent/path/to/file.xyz'))->toBe(false);
    });

    it("checks if path is a file", function() {
        $fs = new RealFilesystem();
        expect($fs->isFile(__FILE__))->toBe(true)
            ->and($fs->isFile(__DIR__))->toBe(false);
    });

    it("checks if path is a directory", function() {
        $fs = new RealFilesystem();
        expect($fs->isDir(__DIR__))->toBe(true)
            ->and($fs->isDir(__FILE__))->toBe(false);
    });

    it("reads file contents", function() {
        $fs = new RealFilesystem();
        $content = $fs->read(__FILE__);
        expect($content)->toContain('RealFilesystem');
    });

    it("reads file as lines", function() {
        $fs = new RealFilesystem();
        $lines = $fs->readLines(__FILE__);
        expect(count($lines) > 0)->toBe(true)
            ->and($lines[0])->toContain('<?php');
    });

    it("writes and reads back a file", function() {
        $fs = new RealFilesystem();
        $tmp = sys_get_temp_dir() . '/phpspec_real_fs_test_' . uniqid() . '.txt';
        $fs->write($tmp, 'hello phpspec');
        expect($fs->read($tmp))->toBe('hello phpspec');
        unlink($tmp);
    });

    it("creates directory when writing to non-existent path", function() {
        $fs = new RealFilesystem();
        $dir = sys_get_temp_dir() . '/phpspec_real_fs_mkdir_' . uniqid();
        $file = $dir . '/test.txt';
        $fs->write($file, 'content');
        expect($fs->exists($file))->toBe(true);
        unlink($file);
        rmdir($dir);
    });

    it("refuses to write where it may not, in a sentence, with no warning printed", function() {
        if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_getuid') && posix_getuid() === 0)) {
            skip('File modes do not stop this user writing.');
        }
        $fs = new RealFilesystem();
        $dir = sys_get_temp_dir() . '/phpspec_real_fs_locked_' . uniqid();
        mkdir($dir);
        chmod($dir, 0555);

        try {
            expect(fn() => $fs->write($dir . '/offers.json', '{}'))->toThrow(new RuntimeException(sprintf('Cannot write %s/offers.json: permission denied.', $dir)))
                ->and(fn() => $fs->write($dir . '/ai/journal.jsonl', '{}'))->toThrow(new RuntimeException(sprintf('Cannot create %s/ai: permission denied.', $dir)));
        } finally {
            chmod($dir, 0755);
            rmdir($dir);
        }
    });

    it("deletes a file, and leaves a path with nothing there alone", function() {
        $file = sys_get_temp_dir() . '/phpspec_delete_' . getmypid() . '.php';
        file_put_contents($file, '<?php');
        $fs = new RealFilesystem();

        $fs->delete($file);
        $fs->delete($file);

        expect(file_exists($file))->toBeFalse();
    });

    it("scans a directory", function() {
        $fs = new RealFilesystem();
        $entries = $fs->scandir(__DIR__);
        expect(in_array('.', $entries))->toBe(true)
            ->and(in_array('..', $entries))->toBe(true);
    });

    it("creates directories recursively", function() {
        $fs = new RealFilesystem();
        $dir = sys_get_temp_dir() . '/phpspec_mkdir_' . uniqid() . '/nested';
        $fs->mkdir($dir);
        expect($fs->isDir($dir))->toBe(true);
        rmdir($dir);
        rmdir(dirname($dir));
    });

    it("requires a PHP file", function() {
        $fs = new RealFilesystem();
        $tmp = sys_get_temp_dir() . '/phpspec_require_' . uniqid() . '.php';
        file_put_contents($tmp, '<?php return ["key" => "value"];');
        $result = $fs->requirePhp($tmp);
        expect($result)->toBe(["key" => "value"]);
        unlink($tmp);
    });

    it("reads no lines from a path that is not a file, without a word about it", function() {
        set_error_handler(function (int $severity, string $message): bool { throw new \ErrorException($message, 0, $severity); });

        try {
            $lines = (new RealFilesystem())->readLines("/nowhere/Double.php(173) : eval()'d code");
        } finally {
            restore_error_handler();
        }

        expect($lines)->toBe([]);
    });

});
