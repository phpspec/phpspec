<?php

use PhpSpec\Console\Command\Pair\RoleState;
use PhpSpec\Console\Command\Pair\StatusBar;

describe(StatusBar::class, function () {

    it('shows the working directory, the provider, and the model when AI is on', function () {
        $bar = new StatusBar('~/lab/test-phpspec-9', true, 'google', new RoleState(), null, 'gemini-3.1-pro-preview');

        [$status, $role] = $bar->lines(120);

        expect($status)->toContain('~/lab/test-phpspec-9')
            ->and($status)->toContain('ai: on')
            ->and($status)->toContain('provider: google')
            ->and($status)->toContain('model: gemini-3.1-pro-preview')
            ->and($role)->toContain('ai is navigator')
            ->and($role)->toContain('/swap');
    });

    it('leaves the model segment out when no model is known', function () {
        $bar = new StatusBar('~/x', true, 'google', new RoleState());

        [$status] = $bar->lines(80);

        expect($status)->toContain('provider: google')
            ->and($status)->not()->toContain('model:');
    });

    it('reflects the AI driving after a swap', function () {
        $roleState = new RoleState();
        $roleState->swap();

        $bar = new StatusBar('~/x', true, 'google', $roleState);

        [, $role] = $bar->lines(80);

        expect($role)->toContain('ai is driver');
    });

    it('shows ai off and a hint to enable when no provider is configured', function () {
        $bar = new StatusBar('~/x', false, null, new RoleState());

        [$status, $role] = $bar->lines(80);

        expect($status)->toContain('ai: off')
            ->and($status)->not()->toContain('provider')
            ->and($role)->toContain('ai: section')
            ->and($role)->not()->toContain('navigator');
    });

    it('shows ai unavailable when a configured provider could not start', function () {
        $bar = new StatusBar('~/x', false, 'anthropic', new RoleState(), 'provider package not installed');

        [$status, $role] = $bar->lines(80);

        expect($status)->toContain('ai: unavailable')
            ->and($role)->toContain('could not start')
            ->and($role)->not()->toContain('navigator');
    });

    it('abbreviates the home-directory prefix to ~', function () {
        expect(StatusBar::abbreviateHome('/home/md/lab/proj', '/home/md'))->toBe('~/lab/proj')
            ->and(StatusBar::abbreviateHome('/var/www', '/home/md'))->toBe('/var/www')
            ->and(StatusBar::abbreviateHome('/home/md/x', ''))->toBe('/home/md/x');
    });

    it('right-aligns the provider info within the given width', function () {
        $bar = new StatusBar('~/x', true, 'google', new RoleState());

        [$status] = $bar->lines(80);

        // working dir on the left, provider info flush to the right
        $plain = preg_replace('/\033\[[0-9;]*m/', '', $status);
        expect(strpos($plain, '~/x'))->toBeLessThan((int) strpos($plain, 'ai: on'));
    });

});
