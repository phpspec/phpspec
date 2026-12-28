<?php

use PhpSpec\CodeGeneration\SurroundingCode;
use PhpSpec\Result\Detail;
use PhpSpec\Result\Detail\Failed;
use PhpSpec\Result\Detail\Successful;

describe("Detail classes", function() {

    context("Successful", function() {
        it("is successful and has no failure", function() {
            $detail = Successful::matcher();
            expect($detail->isSuccessful())->toBe(true)
                ->and($detail->isFailure())->toBe(false)
                ->and($detail->getFailure())->toBe(Detail::Nothing)
                ->and($detail->getSurroundingCode())->toBe([])
                ->and($detail->getLine())->toBeNull()
                ->and($detail->getFile())->toBeNull();
        });
    });

    context("Failed", function() {
        it("carries expected, actual, message, code, line, and file", function() {
            $failed = Failed::matcher(
                "expected_val",
                "actual_val",
                "Expected expected_val to be actual_val",
                new SurroundingCode(__FILE__, __LINE__),
                42,
                "/path/to/file.php"
            );

            expect($failed->isSuccessful())->toBe(false)
                ->and($failed->isFailure())->toBe(true)
                ->and($failed->getFailure())->toBe("Expected expected_val to be actual_val")
                ->and($failed->getExpected())->toBe("expected_val")
                ->and($failed->getActual())->toBe("actual_val")
                ->and($failed->getLine())->toBe(42)
                ->and($failed->getFile())->toBe("/path/to/file.php")
                ->and($failed->getSurroundingCode())->toBeOfType('array')
                ->and($failed->getFakeExpression())->toBeNull();
        });

        it("carries a fake expression when provided", function() {
            $failed = Failed::matcher(
                "x", "y", "msg",
                new SurroundingCode(__FILE__, __LINE__),
                1, __FILE__, "'hello'"
            );
            expect($failed->getFakeExpression())->toBe("'hello'");
        });
    });

});
