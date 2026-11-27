<?php

require_once __DIR__ . '/../includes/surveys.php';

function expectSurveyCategory(array $survey, int $now, string $expected): void
{
    $actual = surveyListCategory($survey, $now);
    if ($actual !== $expected) {
        throw new RuntimeException("Expected {$expected}, got {$actual}.");
    }
}

$now = strtotime('2026-11-27 12:00:00');
$survey = ['status' => 'published', 'expires_at' => null, 'response_id' => null];
expectSurveyCategory($survey, $now, 'active');
expectSurveyCategory(array_merge($survey, ['response_id' => 1]), $now, 'completed');
expectSurveyCategory(array_merge($survey, ['expires_at' => '2026-11-27 12:00:00']), $now, 'active');
expectSurveyCategory(array_merge($survey, ['expires_at' => '2026-11-27 11:59:59']), $now, 'archive');
expectSurveyCategory(array_merge($survey, ['status' => 'ended', 'response_id' => 1]), $now, 'archive');
expectSurveyCategory(array_merge($survey, ['expires_at' => '2026-11-27 11:59:59', 'response_id' => 1]), $now, 'archive');

echo "Survey list category checks passed.\n";
