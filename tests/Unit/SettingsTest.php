<?php

use TiaPerformance\Settings;

test('default options are safe and project independent', function () {
    $settings = new Settings;
    expect($settings->vitest)->toBeFalse()
        ->and($settings->inheritEnv)->toBeFalse()
        ->and($settings->requirePcov)->toBeFalse()
        ->and($settings->normalizeAiAgent)->toBeFalse()
        ->and($settings->serializeRuns)->toBeTrue()
        ->and($settings->defaultBranch)->toBe('main')
        ->and($settings->usesVue(sys_get_temp_dir().'/nonexistent-tia-project'))->toBeFalse();
});

test('external fixture paths cannot escape the project', function (string $path) {
    expect(fn () => new Settings(extraInputs: [$path]))->toThrow(InvalidArgumentException::class);
})->with(['../outside', '/tmp/outside', 'a/../outside', 'C:\\outside']);

test('invalid configuration is rejected', function () {
    expect(fn () => new Settings(frontend: 'unknown'))->toThrow(InvalidArgumentException::class);
    expect(fn () => new Settings(processes: 0))->toThrow(InvalidArgumentException::class);
});

test('normalizing AI_AGENT cannot conflict with a full-only flag', function () {
    expect(fn () => new Settings(normalizeAiAgent: true, fullOnlyEnv: ['AI_AGENT']))
        ->toThrow(InvalidArgumentException::class, 'normalize_ai_agent');
});

test('keyed JSON globs must stay inside the project and name JSON files', function (string $glob) {
    expect(fn () => new Settings(keyedJson: [$glob]))->toThrow(InvalidArgumentException::class, 'keyed_json');
})->with(['../lang/en.json', '/lang/en.json', 'lang/*.php', 'lang\\en.json']);
