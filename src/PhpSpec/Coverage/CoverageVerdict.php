<?php

/*
 * This file is part of PhpSpec, A php toolset to drive emergent
 * design by specification.
 *
 * (c) Marcello Duarte <marcello.duarte@gmail.com>
 * (c) Konstantin Kudryashov <ever.zet@gmail.com>
 * (c) Ciaran McNulty <ciaran@ciaranmcnulty.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpSpec\Coverage;

/**
 * @internal
 * What a coverage run concluded: how much of the source the specs executed,
 * lines and branches, and the thresholds it was asked to meet. A plain value, so the one place that
 * measured it says it once and everything downstream (the console line, the exit
 * code, the agent document) derives from the same statement.
 */
final readonly class CoverageVerdict
{
    /**
     * @param Percentage $percentage executable source lines covered
     * @param float|null $required the --coverage-min threshold, or null when none was asked for
     * @param list<string> $unrecorded the source files with no coverage recorded during an example or scenario, which the percentage cannot speak for
     * @param Percentage|null $branches the branches that ran, or null when the engine recorded none
     * @param float|null $requiredBranches the --coverage-min-branches threshold, or null when none was asked for
     */
    public function __construct(
        public Percentage $percentage,
        public ?float $required = null,
        public array $unrecorded = [],
        public ?Percentage $branches = null,
        public ?float $requiredBranches = null,
    ) {}

    /**
     * Whether the run met what was asked of it, of lines and of branches.
     */
    public function met(): bool
    {
        return $this->linesMet() && $this->branchesMet();
    }

    /**
     * Whether the lines met their threshold. A run with none has nothing to
     * fall short of; one missing the coverage of a source file cannot meet
     * one.
     */
    public function linesMet(): bool
    {
        return $this->required === null || ($this->unrecorded === [] && $this->percentage->reaches($this->required));
    }

    /**
     * Whether the branches met their threshold. A run with none has nothing
     * to fall short of; one missing the coverage of a source file, or whose
     * engine recorded no branches, cannot meet one.
     */
    public function branchesMet(): bool
    {
        return $this->requiredBranches === null || ($this->unrecorded === [] && $this->branches !== null && $this->branches->reaches($this->requiredBranches));
    }

    /**
     * The percentage cut to the places the threshold is written to, one at
     * least, so it reads below the threshold exactly when it is.
     */
    public function shown(): string
    {
        return $this->percentage->cut($this->places($this->required));
    }

    /**
     * The threshold to the same places as the percentage beside it.
     */
    public function shownRequired(): ?string
    {
        return $this->required === null ? null : number_format($this->required, $this->places($this->required), '.', '');
    }

    /**
     * The branches that ran, cut as the lines are to their own threshold, or
     * null when none were recorded.
     */
    public function shownBranches(): ?string
    {
        return $this->branches?->cut($this->places($this->requiredBranches));
    }

    public function shownRequiredBranches(): ?string
    {
        return $this->requiredBranches === null ? null : number_format($this->requiredBranches, $this->places($this->requiredBranches), '.', '');
    }

    /**
     * The exit code this verdict demands, or null when it demands none.
     */
    public function exitCode(): ?int
    {
        return $this->met() ? null : 1;
    }

    private function places(?float $required): int
    {
        return max(1, $required === null ? 0 : (new Threshold($required))->places());
    }
}
