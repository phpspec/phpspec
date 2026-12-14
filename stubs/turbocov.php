<?php

/*
 * What static analysis needs to know of the turbocov extension, which it has
 * no stubs for: https://github.com/shipmonk-rnd/turbocov
 */

namespace turbocov;

use RuntimeException;

final class CannotCollectException extends RuntimeException {}

/**
 * @throws CannotCollectException
 */
function ensure_can_collect(): void {}

/**
 * @throws CannotCollectException
 */
function start(): void {}

/**
 * @return array<string, array<int, int>> file => line => 1, for each line that ran since start()
 */
function stop(): array {}

/**
 * @param list<string> $files
 * @return array<string, array<int, int>> file => line => -1, for each line of the files there is to run
 */
function get_executable_lines(array $files): array {}

/**
 * @return array{lines: array<string, array<int, int>>, branches: array<string, array<string, array<int, int>>>} what stop() gives, and file => function => branch number => 1, for each branch that ran since start()
 * @throws CannotCollectException while turbocov.branches is off
 */
function stop_with_branches(): array {}

/**
 * @param list<string> $files
 * @return array<string, array<string, list<array{int, int}>>> file => function => the first and last line of each of its branches, the number of a branch being its place in the list
 * @throws CannotCollectException while turbocov.branches is off
 */
function get_executable_branches(array $files): array {}

/**
 * @return array{disabled_reason: string|null, collecting: bool}
 */
function get_status(): array {}
