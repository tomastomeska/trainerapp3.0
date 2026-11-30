<?php
require_once __DIR__ . '/../includes/admin_auth.php';
require_once __DIR__ . '/header.php';
require_once __DIR__ . '/../includes/push_reminder_templates.php';

requireAdminLogin();

$pdo = getDB();
$error = null;
$templates = pushReminderTemplateDefaults();
$allowedVariables = pushReminderTemplateAllowedVariables();

try {
    $templates = pushLoadReminderTemplates($pdo);
} catch (Throwable $e) {
    error_log('Push reminder template load failed: ' . get_class($e) . ': ' . $e->getMessage());
    $error = 'Uložené šablony se nepodařilo načíst. Zkontrolujte serverový log; zobrazeny jsou výchozí texty.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCsrf(is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '')) {
        $error = 'Neplatný bezpečnostní token.';
    } elseif (($_POST['action'] ?? '') !== 'save_templates') {
        $error = 'Neznámá akce.';
    } elseif (!is_array($_POST['templates'] ?? null)) {
        $error = 'Formulář neobsahuje platné šablony.';
    } else {
        try {
            $templates = pushSaveReminderTemplates($pdo, $_POST['templates']);
            flash('success', 'Šablony push oznámení byly uloženy.');
            redirect(BASE_URL . '/admin/push_notification_templates.php');
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
            $templates = array_replace($templates, array_filter(
                $_POST['templates'],
                static fn($value): bool => is_string($value)
            ));
        } catch (Throwable $e) {
            error_log('Push reminder template save failed: ' . get_class($e) . ': ' . $e->getMessage());
            $error = 'Šablony se nepodařilo uložit. Zkontrolujte serverový log.';
        }
    }
}

$previewExamples = [
    'diary_title' => ['title' => 'Večerní lék', 'time' => '18:30'],
    'diary_body' => ['time' => '18:30', 'title' => 'Večerní lék', 'quantity' => ' (1 tableta)', 'location' => ' – doma'],
    'calendar_title' => ['title' => 'Trénink', 'time' => '18:30'],
    'calendar_athlete_body' => ['time' => '18:30', 'title' => 'trénink', 'location' => 'Sportovní hala'],
    'calendar_coach_body' => ['time' => '18:30', 'title' => 'trénink', 'participants_clause' => ' s Janou Novákovou', 'location' => 'Sportovní hala'],
    'calendar_event_title' => ['event_type' => 'Nová žádost o termín'],
];
$previewLimits = [
    'diary_title' => 100,
    'diary_body' => 220,
    'calendar_title' => 100,
    'calendar_athlete_body' => 240,
    'calendar_coach_body' => 240,
    'calendar_event_title' => 100,
];
$previewFallbacks = [
    'diary_title' => 'Připomínka z diáře',
    'diary_body' => 'Za hodinu máte naplánovanou připomínku.',
    'calendar_title' => 'TrainerApp',
    'calendar_athlete_body' => 'Váš trénink dnes začíná v 18:30.',
    'calendar_coach_body' => 'V 18:30 začíná trénink.',
    'calendar_event_title' => 'TrainerApp',
];
$calendarEventTemplateLabels = [
    'calendar_request_received' => 'Sportovec požádal o nový termín',
    'calendar_request_changed' => 'Sportovec změnil žádost o termín',
    'calendar_request_cancelled' => 'Sportovec zrušil žádost o termín',
    'calendar_participation_cancelled' => 'Sportovec zrušil účast',
    'calendar_event_created' => 'Trenér vytvořil termín',
    'calendar_event_changed' => 'Trenér změnil termín',
    'calendar_event_approved' => 'Trenér schválil žádost',
    'calendar_event_cancelled' => 'Trenér zrušil termín',
    'calendar_event_rejected' => 'Trenér zamítl žádost',
];
$calendarEventSample = [
    'athlete_prefix' => 'Sportovec: Jana Nová. ',
    'date_label' => 'Termín',
    'date_time' => '02.01.2030 18:30',
    'location' => 'Tělocvična',
];
$videoTemplateLabels = [
    'video_coach_athlete_body' => 'Trenér sdílí video sportovci',
    'video_admin_athlete_body' => 'Administrátor sdílí video sportovci',
    'video_admin_coach_body' => 'Administrátor sdílí video trenérovi',
];
$videoTemplateExamples = [
    'video_coach_athlete_body' => ['coach_name' => 'Jan Novák', 'video_title' => 'Technika dřepu'],
    'video_admin_athlete_body' => ['video_title' => 'Novinky v aplikaci'],
    'video_admin_coach_body' => ['video_title' => 'Novinky v aplikaci'],
];
$trainingPlanTemplateLabels = [
    'training_plan_title' => 'Nadpis oznámení',
    'training_plan_body' => 'Text oznámení',
];
$trainingPlanTemplateExamples = [
    'training_plan_title' => ['plan_name' => 'Silová příprava'],
    'training_plan_body' => ['coach_name' => 'Jan Novák'],
];
$trainingPlanTemplateLimits = [
    'training_plan_title' => 100,
    'training_plan_body' => 240,
];
$trainingPlanTemplateFallbacks = [
    'training_plan_title' => 'Nový tréninkový plán',
    'training_plan_body' => 'Trenér vám odeslal nový tréninkový plán.',
];
$defaultTemplates = pushReminderTemplateDefaults();
foreach ($calendarEventTemplateLabels as $key => $_label) {
    $previewExamples[$key] = $calendarEventSample;
    $previewLimits[$key] = 240;
    $previewFallbacks[$key] = pushRenderReminderTemplate(
        $defaultTemplates[$key],
        $calendarEventSample,
        240,
        'Událost v kalendáři.'
    );
}
foreach ($videoTemplateLabels as $key => $_label) {
    $previewExamples[$key] = $videoTemplateExamples[$key];
    $previewLimits[$key] = 240;
    $previewFallbacks[$key] = 'Nové video v TrainerApp.';
}
foreach ($trainingPlanTemplateLabels as $key => $_label) {
    $previewExamples[$key] = $trainingPlanTemplateExamples[$key];
    $previewLimits[$key] = $trainingPlanTemplateLimits[$key];
    $previewFallbacks[$key] = $trainingPlanTemplateFallbacks[$key];
}

renderAdminHeader('Šablony push oznámení');
?>
<div class="container-fluid py-3">
    <div class="mb-4">
        <h1 class="h3 mb-1"><i class="fas fa-bell me-2 text-warning"></i>Šablony push oznámení</h1>
        <p class="text-muted mb-0">Upravte texty připomínek, kalendáře, videí a tréninkových plánů. Změny se projeví u nově zařazených oznámení.</p>
    </div>

    <?php if ($error !== null): ?><div class="alert alert-danger" role="alert"><?= h($error) ?></div><?php endif; ?>
    <div class="alert alert-info">
        <strong><i class="fas fa-circle-info me-1"></i>Proměnné</strong>
        <span class="d-block mt-1">Používejte pouze proměnné uvedené pod každým polem. Náhled obsahuje ukázkové údaje; skutečné hodnoty se doplní při odesílání.</span>
    </div>

    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_templates">

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header fw-bold bg-dark text-white"><i class="fas fa-list-check me-2"></i>Připomínka z diáře</div>
            <div class="card-body">
                <div class="row g-4">
                    <div class="col-lg-7">
                        <div class="mb-3">
                            <label class="form-label fw-semibold" for="diary_title">Nadpis oznámení</label>
                            <input class="form-control" id="diary_title" name="templates[diary_title]" maxlength="500" required value="<?= h($templates['diary_title']) ?>">
                            <div class="form-text">Proměnné: <code>{{title}}</code> (název připomínky), <code>{{time}}</code> (čas události).</div>
                        </div>
                        <div>
                            <label class="form-label fw-semibold" for="diary_body">Text oznámení</label>
                            <textarea class="form-control" id="diary_body" name="templates[diary_body]" rows="3" maxlength="500" required><?= h($templates['diary_body']) ?></textarea>
                            <div class="form-text">Proměnné: <code>{{time}}</code>, <code>{{title}}</code>, <code>{{quantity}}</code> (včetně závorek, pokud je vyplněna), <code>{{location}}</code> (včetně pomlčky, pokud je vyplněno).</div>
                        </div>
                    </div>
                    <div class="col-lg-5">
                        <div class="rounded border bg-light p-3 h-100">
                            <div class="small text-muted fw-semibold mb-2">NÁHLED</div>
                            <div class="fw-bold mb-1" data-preview-output="diary_title"><?= h(pushRenderReminderTemplate($templates['diary_title'], $previewExamples['diary_title'], $previewLimits['diary_title'], $previewFallbacks['diary_title'])) ?></div>
                            <div data-preview-output="diary_body"><?= h(pushRenderReminderTemplate($templates['diary_body'], $previewExamples['diary_body'], $previewLimits['diary_body'], $previewFallbacks['diary_body'])) ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header fw-bold bg-dark text-white"><i class="fas fa-calendar-check me-2"></i>Připomínka z kalendáře</div>
            <div class="card-body">
                <div class="mb-4">
                    <label class="form-label fw-semibold" for="calendar_title">Nadpis oznámení</label>
                    <input class="form-control" id="calendar_title" name="templates[calendar_title]" maxlength="500" required value="<?= h($templates['calendar_title']) ?>">
                    <div class="form-text">Proměnné: <code>{{title}}</code> (název události), <code>{{time}}</code> (čas události).</div>
                </div>
                <div class="row g-4">
                    <div class="col-lg-6">
                        <label class="form-label fw-semibold" for="calendar_athlete_body">Text pro sportovce</label>
                        <textarea class="form-control" id="calendar_athlete_body" name="templates[calendar_athlete_body]" rows="3" maxlength="500" required><?= h($templates['calendar_athlete_body']) ?></textarea>
                        <div class="form-text mb-3">Proměnné: <code>{{time}}</code>, <code>{{title}}</code>, <code>{{location}}</code>.</div>
                        <div class="rounded border bg-light p-3">
                            <div class="small text-muted fw-semibold mb-2">NÁHLED PRO SPORTOVCE</div>
                            <div class="fw-bold mb-1" data-preview-output="calendar_title"><?= h(pushRenderReminderTemplate($templates['calendar_title'], $previewExamples['calendar_title'], $previewLimits['calendar_title'], $previewFallbacks['calendar_title'])) ?></div>
                            <div data-preview-output="calendar_athlete_body"><?= h(pushRenderReminderTemplate($templates['calendar_athlete_body'], $previewExamples['calendar_athlete_body'], $previewLimits['calendar_athlete_body'], $previewFallbacks['calendar_athlete_body'])) ?></div>
                        </div>
                    </div>
                    <div class="col-lg-6">
                        <label class="form-label fw-semibold" for="calendar_coach_body">Text pro trenéra</label>
                        <textarea class="form-control" id="calendar_coach_body" name="templates[calendar_coach_body]" rows="3" maxlength="500" required><?= h($templates['calendar_coach_body']) ?></textarea>
                        <div class="form-text mb-3">Proměnné: <code>{{time}}</code>, <code>{{title}}</code>, <code>{{participants_clause}}</code> (včetně „s …“), <code>{{location}}</code>.</div>
                        <div class="rounded border bg-light p-3">
                            <div class="small text-muted fw-semibold mb-2">NÁHLED PRO TRENÉRA</div>
                            <div class="fw-bold mb-1" data-preview-output="calendar_title"><?= h(pushRenderReminderTemplate($templates['calendar_title'], $previewExamples['calendar_title'], $previewLimits['calendar_title'], $previewFallbacks['calendar_title'])) ?></div>
                            <div data-preview-output="calendar_coach_body"><?= h(pushRenderReminderTemplate($templates['calendar_coach_body'], $previewExamples['calendar_coach_body'], $previewLimits['calendar_coach_body'], $previewFallbacks['calendar_coach_body'])) ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header fw-bold bg-dark text-white"><i class="fas fa-calendar-days me-2"></i>Žádosti a změny v kalendáři</div>
            <div class="card-body">
                <p class="text-muted">Tyto zprávy se posílají při žádosti sportovce, vytvoření termínu trenérem, schválení, zamítnutí, změně nebo zrušení. Každý typ události má vlastní text.</p>
                <div class="mb-4">
                    <label class="form-label fw-semibold" for="calendar_event_title">Společný nadpis oznámení</label>
                    <input class="form-control" id="calendar_event_title" name="templates[calendar_event_title]" maxlength="500" required value="<?= h($templates['calendar_event_title']) ?>">
                    <div class="form-text">Proměnná: <code>{{event_type}}</code> (např. „Trenér schválil žádost“).</div>
                    <div class="rounded border bg-light p-3 mt-2">
                        <div class="small text-muted fw-semibold mb-2">NÁHLED NADPISU</div>
                        <div class="fw-bold" data-preview-output="calendar_event_title"><?= h(pushRenderReminderTemplate($templates['calendar_event_title'], $previewExamples['calendar_event_title'], $previewLimits['calendar_event_title'], $previewFallbacks['calendar_event_title'])) ?></div>
                    </div>
                </div>
                <div class="row g-3">
                    <?php foreach ($calendarEventTemplateLabels as $key => $label): ?>
                    <div class="col-12 col-xl-6">
                        <div class="border rounded p-3 h-100">
                            <label class="form-label fw-semibold" for="<?= h($key) ?>"><?= h($label) ?></label>
                            <textarea class="form-control" id="<?= h($key) ?>" name="templates[<?= h($key) ?>]" rows="3" maxlength="500" required><?= h($templates[$key]) ?></textarea>
                            <div class="form-text mb-3">
                                Proměnné:
                                <?php foreach ($allowedVariables[$key] as $index => $variable): ?>
                                    <?= $index > 0 ? ', ' : '' ?><code>{{<?= h($variable) ?>}}</code>
                                <?php endforeach; ?>
                                <?php if (in_array('athlete_prefix', $allowedVariables[$key], true)): ?>
                                    (označení sportovce včetně jména)
                                <?php endif; ?>
                            </div>
                            <div class="rounded bg-light p-3">
                                <div class="small text-muted fw-semibold mb-2">NÁHLED</div>
                                <div data-preview-output="<?= h($key) ?>"><?= h(pushRenderReminderTemplate($templates[$key], $previewExamples[$key], $previewLimits[$key], $previewFallbacks[$key])) ?></div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header fw-bold bg-dark text-white"><i class="fas fa-video me-2"></i>Notifikace videí</div>
            <div class="card-body">
                <p class="text-muted">Tyto texty se použijí, když trenér sdílí video se sportovcem nebo když video přidá administrátor.</p>
                <div class="row g-3">
                    <?php foreach ($videoTemplateLabels as $key => $label): ?>
                    <div class="col-12 col-xl-4">
                        <div class="border rounded p-3 h-100">
                            <label class="form-label fw-semibold" for="<?= h($key) ?>"><?= h($label) ?></label>
                            <textarea class="form-control" id="<?= h($key) ?>" name="templates[<?= h($key) ?>]" rows="3" maxlength="500" required><?= h($templates[$key]) ?></textarea>
                            <div class="form-text mb-3">
                                Proměnné:
                                <?php foreach ($allowedVariables[$key] as $index => $variable): ?>
                                    <?= $index > 0 ? ', ' : '' ?><code>{{<?= h($variable) ?>}}</code>
                                <?php endforeach; ?>
                            </div>
                            <div class="rounded bg-light p-3">
                                <div class="small text-muted fw-semibold mb-2">NÁHLED</div>
                                <div data-preview-output="<?= h($key) ?>"><?= h(pushRenderReminderTemplate($templates[$key], $previewExamples[$key], $previewLimits[$key], $previewFallbacks[$key])) ?></div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header fw-bold bg-dark text-white"><i class="fas fa-clipboard-list me-2"></i>Notifikace tréninkových plánů</div>
            <div class="card-body">
                <p class="text-muted">Sportovec dostane push oznámení, když mu trenér odešle tréninkový plán. Oznámení otevře detail plánu v profilu.</p>
                <div class="row g-3">
                    <?php foreach ($trainingPlanTemplateLabels as $key => $label): ?>
                    <div class="col-12 col-xl-6">
                        <div class="border rounded p-3 h-100">
                            <label class="form-label fw-semibold" for="<?= h($key) ?>"><?= h($label) ?></label>
                            <?php if ($key === 'training_plan_title'): ?>
                                <input class="form-control" id="<?= h($key) ?>" name="templates[<?= h($key) ?>]" maxlength="500" required value="<?= h($templates[$key]) ?>">
                            <?php else: ?>
                                <textarea class="form-control" id="<?= h($key) ?>" name="templates[<?= h($key) ?>]" rows="3" maxlength="500" required><?= h($templates[$key]) ?></textarea>
                            <?php endif; ?>
                            <div class="form-text mb-3">
                                Proměnné:
                                <?php foreach ($allowedVariables[$key] as $index => $variable): ?>
                                    <?= $index > 0 ? ', ' : '' ?><code>{{<?= h($variable) ?>}}</code>
                                <?php endforeach; ?>
                            </div>
                            <div class="rounded bg-light p-3">
                                <div class="small text-muted fw-semibold mb-2">NÁHLED</div>
                                <div data-preview-output="<?= h($key) ?>"><?= h(pushRenderReminderTemplate($templates[$key], $previewExamples[$key], $previewLimits[$key], $previewFallbacks[$key])) ?></div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-end mb-4">
            <button type="submit" class="btn btn-warning fw-bold px-4"><i class="fas fa-save me-2"></i>Uložit šablony</button>
        </div>
    </form>
</div>
<script>
(() => {
    const examples = <?= json_encode($previewExamples, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const limits = <?= json_encode($previewLimits, JSON_THROW_ON_ERROR) ?>;
    const fallbacks = <?= json_encode($previewFallbacks, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    const fields = document.querySelectorAll('[name^="templates["]');

    function renderPreview(key) {
        const field = document.getElementById(key);
        const sample = examples[key];
        if (!field || !sample) return;
        let value = field.value;
        Object.keys(sample).forEach((name) => {
            value = value.split('{{' + name + '}}').join(sample[name]);
        });
        value = value.replace(/[\u0000-\u001f\u007f]+/g, ' ').trim() || fallbacks[key];
        const points = Array.from(value);
        if (points.length > limits[key]) {
            value = points.slice(0, limits[key] - 1).join('') + '…';
        }
        document.querySelectorAll('[data-preview-output="' + key + '"]').forEach((output) => {
            output.textContent = value;
        });
    }

    fields.forEach((field) => {
        field.addEventListener('input', () => renderPreview(field.id));
        renderPreview(field.id);
    });
})();
</script>
<?php renderAdminFooter(); ?>
