<?php

use PhpSpec\Report\Formatter\Agent\ValueExporter;

describe(ValueExporter::class, function () {

    it('passes scalars and null through unchanged', function () {
        expect(ValueExporter::export(42))->toBe(42)
            ->and(ValueExporter::export(3.5))->toBe(3.5)
            ->and(ValueExporter::export(true))->toBe(true)
            ->and(ValueExporter::export(null))->toBe(null);
    });

    it('passes a short string through unchanged', function () {
        expect(ValueExporter::export('hello'))->toBe('hello');
    });

    it('truncates a string longer than 200 characters and says so', function () {
        $out = ValueExporter::export(str_repeat('x', 250));

        expect($out['truncated'])->toBe(true)
            ->and($out['length'])->toBe(250)
            ->and(strlen($out['value']))->toBe(200);
    });

    it('names an object without dumping its graph', function () {
        expect(ValueExporter::export(new \RuntimeException('boom')))->toBe('RuntimeException("boom")');
    });

    it('exports a small array recursively, naming nested objects', function () {
        $out = ValueExporter::export([1, 'two', new \stdClass()]);

        expect($out[0])->toBe(1)
            ->and($out[1])->toBe('two')
            ->and($out[2])->toBe('stdClass');
    });

    it('truncates an array with more than 10 elements and says so', function () {
        $out = ValueExporter::export(range(1, 25));

        expect($out['truncated'])->toBe(true)
            ->and($out['length'])->toBe(25)
            ->and(count($out['value']))->toBe(10)
            ->and($out['value'][0])->toBe(1);
    });

    it('preserves associative array keys', function () {
        expect(ValueExporter::export(['a' => 1, 'b' => 2]))->toBe(['a' => 1, 'b' => 2]);
    });

    it('bounds recursion on a deeply nested array', function () {
        $deep = 'too deep';
        for ($i = 0; $i < 6; $i++) {
            $deep = [$deep];
        }

        $node = ValueExporter::export($deep);
        for ($i = 0; $i < 5; $i++) {
            $node = $node[0];
        }

        expect($node['truncated'])->toBe(true);
    });

    it('names a float JSON cannot hold, at any depth', function () {
        expect(ValueExporter::export(INF))->toBe('INF')
            ->and(ValueExporter::export(-INF))->toBe('-INF')
            ->and(ValueExporter::export(NAN))->toBe('NAN')
            ->and(ValueExporter::export(['value' => INF]))->toBe(['value' => 'INF']);
    });

    it('names a resource by its type rather than failing to encode it', function () {
        $stream = fopen('php://memory', 'r');

        expect(ValueExporter::export($stream))->toBe('resource (stream)');

        fclose($stream);
    });

});
