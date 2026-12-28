<?php

use PhpSpec\Report\HtmlTheme;

describe(HtmlTheme::class, function () {

    it('wraps content in a full HTML document with the brand stylesheet', function () {
        $page = HtmlTheme::page('PhpSpec Results', '<p>content</p>');

        expect($page)->toContain('<!DOCTYPE html>')
            ->and($page)->toContain('<title>PhpSpec Results</title>')
            ->and($page)->toContain('<p>content</p>')
            ->and($page)->toContain('--ps-red')
            ->and($page)->toContain('--ps-green');
    });

    it('renders the header band with the logo, wordmark, a subtitle and meta text', function () {
        $header = HtmlTheme::header('Results', '4 examples · 2 failures');

        expect($header)->toContain('phpspec')
            ->and($header)->toContain('Results')
            ->and($header)->toContain('4 examples · 2 failures')
            ->and($header)->toContain('class="band"')
            ->and($header)->toContain('data:image/png;base64,')
            ->and($header)->toContain('alt="phpspec"');
    });

    it('renders the pass-ratio meter with a clamped width', function () {
        expect(HtmlTheme::meter(50.0))->toContain('width:50.0%')
            ->and(HtmlTheme::meter(150.0))->toContain('width:100.0%')
            ->and(HtmlTheme::meter(-10.0))->toContain('width:0.0%');
    });
});
