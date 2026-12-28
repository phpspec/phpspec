<?php

use PhpSpec\Result\MatchResult;
use PhpSpec\Report\Typed;
use PhpSpec\Result\Result;

describe(MatchResult::class, function () {

    it('creates a passed result', function () {
        $result = MatchResult::passed();
        expect($result)->toBeAnInstanceOf(MatchResult::class)
            ->and($result->getResult())->toBe(Result::Passed)
            ->and($result->isFailure())->toBe(false)
            ->and($result->getMessage())->toBe(MatchResult::passed()->getMessage())
            ->and($result->getCode())->toBe([])
            ->and($result->getLine())->toBeNull()
            ->and($result->getFile())->toBeNull()
            ->and($result->getExpected())->toBeNull()
            ->and($result->getActual())->toBeNull()
            ->and($result->getFakeExpression())->toBeNull();
    });

    it('keeps the objects a failure compared as they stood when it failed', function () {
        $point = (object) ['x' => 1];
        $failure = MatchResult::failed($point, [(object) ['x' => 5]], 'Expected stdClass to be like stdClass', __FILE__, __LINE__);
        $point->x = 9;

        expect(Typed::value($failure->getExpected()))->toBe('stdClass{x: 1}')
            ->and(Typed::value($failure->getActual()))->toBe('[stdClass{x: 5}]');
    });

    it('creates a failed result', function () {
        $result = MatchResult::failed('expected', 'actual', 'Expected expected to be actual', __FILE__, __LINE__);
        expect($result)->toBeAnInstanceOf(MatchResult::class)
            ->and($result->getResult())->toBe(Result::Failed)
            ->and($result->isFailure())->toBe(true)
            ->and($result->getMessage())->toBe('Expected expected to be actual')
            ->and($result->getLine())->toBeOfType('int')
            ->and($result->getFile())->toBe(__FILE__)
            ->and($result->getExpected())->toBe('expected')
            ->and($result->getActual())->toBe('actual')
            ->and($result->getCode())->toBeOfType('array');
    });

    it('returns null fake expression when not provided', function () {
        $result = MatchResult::failed('a', 'b', 'msg', __FILE__, __LINE__);
        expect($result->getFakeExpression())->toBeNull();
    });

    it('carries fake expression when provided', function () {
        $result = MatchResult::failed('a', 'b', 'msg', __FILE__, __LINE__, "'hello'");
        expect($result->getFakeExpression())->toBe("'hello'");
    });

    it('returns empty results array', function () {
        $result = MatchResult::passed();
        expect($result->getResults())->toBe([]);
    });

    it('returns expected value from failed result', function () {
        $result = MatchResult::failed('expected_val', 'actual_val', 'msg', __FILE__, __LINE__);
        expect($result->getExpected())->toBe('expected_val')
            ->and($result->getActual())->toBe('actual_val');
    });

    it('returns null expected/actual for passed result', function () {
        $result = MatchResult::passed();
        expect($result->getExpected())->toBeNull()
            ->and($result->getActual())->toBeNull()
            ->and($result->getFakeExpression())->toBeNull();
    });

    it('carries the matcher name when provided', function () {
        $result = MatchResult::failed('a', 'b', 'msg', __FILE__, __LINE__, null, 'toBe');
        expect($result->getMatcher())->toBe('toBe');
    });

    it('returns null matcher when not provided', function () {
        $result = MatchResult::failed('a', 'b', 'msg', __FILE__, __LINE__);
        expect($result->getMatcher())->toBeNull();
    });

    it('returns null matcher for a passed result', function () {
        expect(MatchResult::passed()->getMatcher())->toBeNull();
    });

    it('carries the negated flag when the matcher was negated', function () {
        $result = MatchResult::failed('a', 'b', 'msg', __FILE__, __LINE__, null, 'toBe', true);
        expect($result->isNegated())->toBe(true);
    });

    it('is not negated by default', function () {
        $result = MatchResult::failed('a', 'b', 'msg', __FILE__, __LINE__);
        expect($result->isNegated())->toBe(false);
    });

});
