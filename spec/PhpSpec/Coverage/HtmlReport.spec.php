<?php

use PhpSpec\Coverage\BranchCounts;
use PhpSpec\Coverage\HtmlReport;

describe(HtmlReport::class, function () {

    beforeEach(function () {
        $this->dir = sys_get_temp_dir() . '/phpspec_html_cov_' . uniqid();
    });

    afterEach(function () {
        if (is_dir($this->dir)) {
            array_map('unlink', glob($this->dir . '/*.html') ?: []);
            rmdir($this->dir);
        }
    });

    it('renders a branded index with the coverage table and meter', function () {
        $report = new HtmlReport();

        $report->render(['PhpSpec/Loader.php' => [1 => 1, 2 => -1]], $this->dir);

        $index = (string) file_get_contents($this->dir . '/index.html');
        expect($index)->toContain('<!DOCTYPE html>')
            ->and($index)->toContain('class="wordmark"')
            ->and($index)->toContain('class="meter"')
            ->and($index)->toContain('class="coverage"')
            ->and($index)->toContain('PhpSpec/Loader.php')
            ->and($index)->toContain('1/2');
    });

    it('grades coverage bars by percentage', function () {
        $report = new HtmlReport();

        $report->render([
            'PhpSpec/Loader.php' => [1 => 1, 2 => 1],
            'PhpSpec/Runner.php' => [1 => 1, 2 => -1, 3 => -1, 4 => -1],
        ], $this->dir);

        $index = (string) file_get_contents($this->dir . '/index.html');
        expect($index)->toContain('class="hi"')
            ->and($index)->toContain('class="lo"');
    });

    it('renders per-file source pages with hit and miss line classes', function () {
        $report = new HtmlReport();

        $report->render(['PhpSpec/Loader.php' => [17 => 1, 18 => -1]], $this->dir);

        $page = (string) file_get_contents($this->dir . '/PhpSpec_Loader.php.html');
        expect($page)->toContain('class="wordmark"')
            ->and($page)->toContain('class="source"')
            ->and($page)->toContain('<tr class="hit">')
            ->and($page)->toContain('<tr class="miss">')
            ->and($page)->toContain('Back to index');
    });

    it('shows the branches of each file that ran, and of all, when it is given them', function () {
        $report = new HtmlReport();

        $report->render(
            ['PhpSpec/Loader.php' => [17 => 1, 18 => -1], 'PhpSpec/Runner.php' => [17 => 1]],
            $this->dir,
            new BranchCounts(['PhpSpec/Loader.php' => [17 => [3, 4], 18 => [0, 1]]]),
        );

        $index = (string) file_get_contents($this->dir . '/index.html');
        expect($index)->toContain('<th>Branches</th>')
            ->and($index)->toContain('<td class="num">3/5</td>')
            ->and($index)->toContain('<td class="num">60.0%</td>')
            ->and($index)->toContain('<td class="num">0/0</td>')
            ->and($index)->toContain('3/5 branches')
            ->and((string) file_get_contents($this->dir . '/PhpSpec_Loader.php.html'))->toContain('3/5 branches');
    });

    it('marks a line that ran and holds a branch that did not, and says how many', function () {
        $report = new HtmlReport();

        $report->render(['PhpSpec/Loader.php' => [17 => 1, 18 => -1, 19 => 1]], $this->dir, new BranchCounts(['PhpSpec/Loader.php' => [17 => [3, 4], 18 => [0, 1], 19 => [2, 2]]]));

        $page = (string) file_get_contents($this->dir . '/PhpSpec_Loader.php.html');
        expect($page)->toContain('<tr class="hit partial" title="1 of 4 branches did not run"><td class="ln">17</td>')
            ->and($page)->toContain('<tr class="miss"><td class="ln">18</td>')
            ->and($page)->toContain('<tr class="hit"><td class="ln">19</td>');
    });

    it('says nothing of branches when it is given none', function () {
        $report = new HtmlReport();

        $report->render(['PhpSpec/Loader.php' => [17 => 1]], $this->dir);

        expect((string) file_get_contents($this->dir . '/index.html'))->not()->toContain('ranches')
            ->and((string) file_get_contents($this->dir . '/PhpSpec_Loader.php.html'))->not()->toContain('ranches');
    });

    it('reads each file\'s source from below the directories it reports on', function () {
        $report = new HtmlReport(['src', 'spec/PhpSpec']);

        $report->render(['Coverage/HtmlReport.spec.php' => [18 => 1]], $this->dir);

        expect((string) file_get_contents($this->dir . '/Coverage_HtmlReport.spec.php.html'))->toContain('renders a branded index with the coverage table and meter');
    });
});
