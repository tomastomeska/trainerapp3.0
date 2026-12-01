<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/coach_contacts.php';

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function expectContact(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

expectContact(coachContactUrl('example.com/profile') === 'https://example.com/profile', 'URLs without a scheme should use HTTPS.');
expectContact(coachContactUrl('') === null && coachContactPhone('') === null, 'Empty contacts should be removable.');
expectContact(coachContactPhone('+420 123 456 789') === '+420 123 456 789', 'Formatted phone numbers should be accepted.');
foreach (['javascript:alert(1)', 'ftp://example.com', 'https://user@example.com', 'https://example.com/' . str_repeat('a', 500)] as $invalid) {
    try {
        coachContactUrl($invalid);
        throw new RuntimeException('Invalid URL was accepted: ' . $invalid);
    } catch (InvalidArgumentException $e) {
    }
}
foreach (['123;456', '12', '+420' . "\n" . '123'] as $invalid) {
    try {
        coachContactPhone($invalid);
        throw new RuntimeException('Invalid phone number was accepted.');
    } catch (InvalidArgumentException $e) {
    }
}

$links = coachContactLinks([
    'email' => 'coach@example.com',
    'contact_phone' => '+420 123 456 789',
    'contact_instagram' => 'https://instagram.com/coach',
    'contact_other' => 'example.com/social',
]);
expectContact(count($links) === 4, 'Only filled contacts should be displayed.');
expectContact($links[0][2] === 'tel:+420123456789', 'Phone link must be dialable.');
expectContact($links[1][2] === 'mailto:coach@example.com', 'Email link must open mail.');
expectContact(coachContactLinks(['email' => 'coach?name@example.com'])[0][2] === 'mailto:coach%3Fname@example.com', 'Email URI special characters must be encoded.');
expectContact(coachContactLinks([]) === [], 'No contacts must produce no links.');
ob_start();
renderCoachContacts('<Coach>', $links);
$html = ob_get_clean();
expectContact(strpos($html, '&lt;Coach&gt;') !== false && strpos($html, '<Coach>') === false, 'Coach names must be escaped.');
expectContact(strpos($html, 'data-bs-toggle') === false && strpos($html, 'collapse') === false && strpos($html, 'fab fa-instagram') !== false, 'Contact icons must be visible without clicking the coach name.');
expectContact(strpos($html, 'rel="noopener noreferrer"') !== false, 'External links must be isolated.');
ob_start();
renderCoachContacts('Coach', []);
$html = ob_get_clean();
expectContact(strpos($html, 'data-bs-toggle') === false, 'Empty contacts must not create a toggle.');

echo "Coach contact checks passed.\n";
