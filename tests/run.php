<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;
$currentGroup = 'general';

function slang_group(string $name, Closure $tests): void
{
    global $currentGroup;

    $previous = $currentGroup;
    $currentGroup = $name;
    echo "GROUP {$name}\n";
    $tests();
    $currentGroup = $previous;
}

function slang_test(string $name, Closure $test): void
{
    global $passed, $failed, $currentGroup;

    try {
        $test();
        $passed++;
        echo "PASS [{$currentGroup}] {$name}\n";
    } catch (Throwable $exception) {
        $failed++;
        echo "FAIL [{$currentGroup}] {$name}\n";
        echo '  ' . $exception->getMessage() . "\n";
    }
}

function slang_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function slang_assert_contains(string $needle, string $haystack, string $message): void
{
    slang_assert(str_contains($haystack, $needle), $message);
}

function slang_path(string $path): string
{
    global $root;

    return $root . '/' . ltrim($path, '/');
}

function slang_read(string $path): string
{
    $absolute = slang_path($path);
    slang_assert(is_file($absolute), 'Expected file to exist: ' . $path);

    return (string) file_get_contents($absolute);
}

/**
 * @return array<string, mixed>
 */
function slang_config(string $path): array
{
    $absolute = slang_path($path);
    slang_assert(is_file($absolute), 'Expected config file to exist: ' . $path);

    $config = require $absolute;
    slang_assert(is_array($config), 'Config must return an array: ' . $path);

    return $config;
}

slang_group('package', function () use ($root): void {
    slang_test('composer declares evo-ui dependency and repeatable test script', function () use ($root): void {
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $evoUiConstraint = $composer['require']['evolution-cms/evo-ui'] ?? null;
        slang_assert(is_string($evoUiConstraint) && trim($evoUiConstraint) !== '', 'sLang must require evolution-cms/evo-ui with a non-empty version constraint.');
        slang_assert(($composer['license'] ?? null) === 'GPL-3.0-or-later', 'Composer license must use a non-deprecated SPDX identifier.');
        slang_assert(($composer['scripts']['test'] ?? null) === 'php tests/run.php', 'Composer test script must run the repeatable compatibility suite.');
        slang_assert(($composer['extra']['laravel']['priority']['Seiger\\sLang\\sLangServiceProvider'] ?? null) === 20, 'sLang service provider priority must stay first for language routing.');
    });
});

slang_group('dictionary-table', function (): void {
    slang_test('dictionary table config uses evo-ui inline editing and header actions', function (): void {
        $table = slang_config('config/translates/table.php');

        slang_assert(($table['provider'] ?? null) === \Seiger\sLang\Tables\TranslatesTableData::class, 'Dictionary table must use TranslatesTableData provider.');
        slang_assert(($table['views'] ?? []) === ['table'], 'Dictionary table must stay table-only.');
        slang_assert(($table['inline']['save_provider'] ?? null) === 'updateInlineField', 'Dictionary table must save fields inline.');
        slang_assert(($table['modal']['enabled'] ?? false) === true, 'Dictionary table must enable the evo-ui create modal.');
        slang_assert(($table['modal']['save_provider'] ?? null) === 'saveModal', 'Dictionary create modal must save through provider.');
        slang_assert(($table['modal']['row_dblclick'] ?? true) === false, 'Dictionary rows must not open the create modal on double click.');
        slang_assert(str_contains((string) ($table['wire_target'] ?? ''), 'openCreateModal'), 'Dictionary table must expose create modal action.');
        slang_assert(str_contains((string) ($table['wire_target'] ?? ''), 'saveModal'), 'Dictionary table must expose modal save action.');
        slang_assert(!str_contains((string) ($table['wire_target'] ?? ''), 'createInlineRow'), 'Dictionary toolbar must not create random inline rows.');
        slang_assert(str_contains((string) ($table['wire_target'] ?? ''), 'runInlineFieldAction'), 'Dictionary table must expose inline actions.');
        slang_assert(str_contains((string) ($table['wire_target'] ?? ''), 'runHeaderAction'), 'Dictionary table must expose header actions.');
        slang_assert(str_contains((string) ($table['wire_target'] ?? ''), 'runTableAction'), 'Dictionary table must expose toolbar provider actions.');
        slang_assert(str_contains((string) ($table['wire_target'] ?? ''), 'openDeleteModal'), 'Dictionary table must expose standard delete modal action.');
        slang_assert(str_contains((string) ($table['wire_target'] ?? ''), 'deleteConfirmed'), 'Dictionary table must expose standard delete confirmation action.');
        slang_assert(($table['per_page'] ?? null) === 10, 'Dictionary per-page default must be 10.');
        slang_assert(($table['per_page_options'] ?? []) === [5, 10, 20, 30, 50, 100], 'Dictionary per-page options must use the standard set.');
        slang_assert(($table['search']['width'] ?? null) === 'sm', 'Dictionary search must stay compact.');
        slang_assert(($table['columns'][0]['editable'] ?? true) === false, 'Dictionary key column must not be editable online.');
        $createAction = null;
        $syncAction = null;
        foreach ((array) ($table['actions'] ?? []) as $action) {
            if (!is_array($action)) {
                continue;
            }

            if (($action['key'] ?? null) === 'create') {
                $createAction = $action;
            }

            if (($action['key'] ?? null) === 'synchronize') {
                $syncAction = $action;
            }
        }
        slang_assert(($createAction['method'] ?? null) === 'openCreateModal', 'Dictionary plus button must open the create modal.');
        slang_assert(in_array('synchronize', array_column((array) ($table['actions'] ?? []), 'key'), true), 'Dictionary toolbar must include synchronize action.');
        slang_assert(($syncAction['type'] ?? null) === 'wire', 'Dictionary synchronize action must avoid iframe reload.');
        slang_assert(($syncAction['provider'] ?? null) === 'synchronizeTranslations', 'Dictionary synchronize action must call provider through Livewire.');
        slang_assert(($syncAction['placement'] ?? null) === 'controls', 'Dictionary synchronize action must render near search controls.');
        slang_assert(in_array('delete', array_column((array) ($table['actions'] ?? []), 'key'), true), 'Dictionary toolbar must include delete action for selected row.');
        slang_assert(in_array('delete', array_column((array) ($table['row_actions'] ?? []), 'key'), true), 'Dictionary rows must include delete action.');
    });

    slang_test('dictionary provider creates dynamic language columns and saves inline translations', function (): void {
        $provider = slang_read('src/Tables/TranslatesTableData.php');

        foreach ([
            'public function columns(array $columns): array',
            'collect(sLang::langConfig())',
            "'key' => \$locale",
            "'editable' => \$canWrite",
            "'inline_actions'",
            "'provider' => 'autoTranslateInlineField'",
            "'header_actions'",
            "'provider' => 'autoTranslateEmptyColumn'",
            'public function modalDefaults',
            'public function modalFields',
            'public function saveModal',
            'ValidationException::withMessages',
            'public function deleteName',
            'public function deleteRow',
            'public function synchronizeTranslations',
            'public function synchronizeAttributes',
            'public function updateInlineField',
            'public function autoTranslateInlineField',
            'public function autoTranslateEmptyColumn',
            'foreach (sLang::langConfig() as $locale)',
            '$this->controller()->deleteTranslate',
            '$controller->updateTranslate',
            '$this->controller()->requireTranslationColumns',
        ] as $marker) {
            slang_assert_contains($marker, $provider, 'Missing dictionary provider marker: ' . $marker);
        }

        $controller = slang_read('src/Controllers/sLangController.php');
        foreach ([
            'public function deleteTranslate',
            'public function discoveredTranslationKeys',
            'public function obsoleteTranslationKeys',
            'public function cleanupObsoleteTranslations',
            'protected function isObsoleteTranslationCandidate',
            '$phrase->delete();',
            '$this->updateLangFiles();',
            "str_starts_with(\$key, 'new.translation.')",
            "trim((string) (\$translate->{\$default} ?? '')) === \$key",
        ] as $marker) {
            slang_assert_contains($marker, $controller, 'Missing controller dictionary lifecycle marker: ' . $marker);
        }
    });
});

slang_group('settings', function (): void {
    slang_test('settings panel uses evo-ui choices and dirty-state form contract', function (): void {
        $component = slang_read('src/Livewire/SettingsPanel.php');
        $view = slang_read('views/livewire/settings-panel.blade.php');

        foreach ([
            'public bool $dirty = false;',
            'public function updatedData',
            'public function toggleChoice',
            'public function removeChoice',
            'public function toggleTv',
            'public function removeTv',
            'public function cleanupObsoleteTranslations',
            'obsoleteTranslationKeys',
            "dispatch('evo-ui:form.saved'",
            'normalizeLanguageSelections',
            'ensureDefaultLanguage',
        ] as $marker) {
            slang_assert_contains($marker, $component, 'Missing settings component marker: ' . $marker);
        }

        foreach ([
            'data-evo-form',
            'data-evo-form-dirty',
            '<x-evo::choices',
            'field="s_lang_config"',
            'field="s_lang_front"',
            'toggle-method="toggleTv"',
            'remove-method="removeTv"',
            ':disabled="!$dirty"',
            'wire:click="cleanupObsoleteTranslations"',
            'wire:confirm="@lang(\'sLang::global.cleanup_obsolete_confirm\')"',
            'cleanup_obsolete_count',
            'evo-ui-form-surface--layout-settings',
            'evo-ui-field__label',
            'evo-ui-option-stack',
            'evo-ui-option-choice',
        ] as $marker) {
            slang_assert_contains($marker, $view, 'Missing settings view marker: ' . $marker);
        }

        slang_assert(!str_contains($view, '<style>'), 'Settings panel must load package CSS instead of inline styles.');
        slang_assert(!str_contains($view, 'slang-settings__'), 'Settings panel must use shared evo-ui primitives instead of local manager layout classes.');

        foreach (['en', 'uk', 'ru', 'fr'] as $locale) {
            $translations = slang_config('lang/' . $locale . '/global.php');

            foreach ([
                'cleanup_obsolete',
                'cleanup_obsolete_help',
                'cleanup_obsolete_action',
                'cleanup_obsolete_confirm',
                'cleanup_obsolete_count',
                'cleanup_obsolete_done',
                'cleanup_obsolete_empty',
            ] as $key) {
                slang_assert(isset($translations[$key]), 'Missing cleanup translation key for ' . $locale . ': ' . $key);
            }
        }
    });
});

slang_group('module-shell', function (): void {
    slang_test('module panel uses evo-ui table and dirty navigation guard', function (): void {
        $panel = slang_read('views/livewire/module-panel.blade.php');

        foreach ([
            '<x-evo::table.livewire',
            'preset="slang.translates"',
            '<livewire:slang.settings-panel',
            'window.EvoUI.form.isDirty()',
            'data-evo-form-dirty',
            'x-on:evo-ui:form.saved.window',
            'data-evo-tab-panel',
        ] as $marker) {
            slang_assert_contains($marker, $panel, 'Missing module shell marker: ' . $marker);
        }
    });

    slang_test('manager chrome keeps module title and standard module icon stable', function (): void {
        $shell = slang_read('views/index.blade.php');
        $managerScript = slang_read('assets/js/manager.js');

        foreach ([
            "\$moduleTitle = __('sLang::global.module_title')",
            'js/manager.js',
            'data-slang-module-title',
        ] as $marker) {
            slang_assert_contains($marker, $shell, 'Missing manager chrome marker: ' . $marker);
        }

        slang_assert(!str_contains($shell, 'css/manager.css'), 'Manager module must not load local manager CSS; module surface is owned by evo-ui.');
        foreach ([
            "document.querySelector('[data-slang-module-title]')",
            'const syncManagerChrome = () => {',
            'doc.title = moduleTitle;',
            'new MutationObserver(syncManagerChrome)',
        ] as $marker) {
            slang_assert_contains($marker, $managerScript, 'Missing manager asset marker: ' . $marker);
        }

        slang_assert(!str_contains($shell, '<script>'), 'Module shell must load manager JS from package assets.');

        foreach ([
            'slang-manager-menu-icon',
            'normalizeModuleIcon',
            'holder.dataset.slangManagerIconSynced',
            "svg.style.width = '1em';",
        ] as $marker) {
            slang_assert(!str_contains($shell, $marker), 'sLang shell must not override manager module icon sizing: ' . $marker);
        }

        foreach (['en', 'uk', 'ru', 'fr'] as $locale) {
            $translations = slang_config('lang/' . $locale . '/global.php');

            slang_assert(($translations['module_icon'] ?? null) === 'tabler-world', 'Module icon must match standard tabler-world for ' . $locale . '.');
            slang_assert(($translations['slang_icon'] ?? null) === 'tabler-world', 'Legacy icon fallback must match standard tabler-world for ' . $locale . '.');
            slang_assert(trim((string) ($translations['module_title'] ?? '')) !== '', 'Module title must be translated for ' . $locale . '.');
        }
    });
});

slang_group('release-cleanup', function (): void {
    slang_test('migrated manager legacy views and endpoints are removed', function (): void {
        foreach ([
            'views/translatesTab.blade.php',
            'views/settingsTab.blade.php',
            'views/partials/pagination.blade.php',
        ] as $path) {
            slang_assert(!is_file(slang_path($path)), 'Migrated manager legacy file must stay removed: ' . $path);
        }

        $module = slang_read('modules/sLangModule.php');
        $controller = slang_read('src/Controllers/sLangController.php');
        $bootstrap = slang_read('src/sLang.php');

        foreach ([
            'case "translate"',
            'case "update"',
            'case "add-new"',
            'case "settings"',
            'saveTranslate',
        ] as $marker) {
            slang_assert(!str_contains($module, $marker), 'Manager module must not expose migrated legacy action: ' . $marker);
        }

        slang_assert_contains("\$action === 'synchronize'", $module, 'Dictionary synchronize action must remain available for template key scanning.');
        slang_assert_contains('parseBlade', $module, 'Dictionary synchronize action must call the legacy backend parser.');

        foreach ([
            "\$action === 'translate-only'",
            'getAutomaticTranslate',
        ] as $marker) {
            slang_assert_contains($marker, $module, 'Resource translation endpoint must stay available: ' . $marker);
        }

        foreach ([
            'public function dictionary',
            'public function saveTranslate',
            'protected function getElementRow',
            'Illuminate\\Pagination\\Paginator',
        ] as $marker) {
            slang_assert(!str_contains($controller, $marker), 'Controller must not keep migrated legacy manager code: ' . $marker);
        }

        slang_assert(!str_contains($bootstrap, 'Paginator::defaultView'), 'sLang bootstrap must not register removed custom paginator view.');
    });
});

slang_group('resource-tabs', function (): void {
    slang_test('legacy resource tabs stay isolated from evo-ui module screens', function (): void {
        $tabs = slang_read('views/tabs.blade.php');
        $general = slang_read('views/resourceGeneralTab.blade.php');
        $templateVariables = slang_read('views/resourceTemplateVariablesTab.blade.php');

        foreach ([
            "@include('sLang::resourceGeneralTab')",
            "@include('sLang::resourceTemplateVariablesTab')",
            "@include('sLang::resourceSettingsTab')",
            'form#mutate',
            'syncTaProxy',
            'window.sLangResourceTabs',
            'data-slang-default-content',
            'data-slang-codemirror-target',
            'data-slang-editor-key',
            'data-slang-translate',
            'data-slang-dirty',
            'data-slang-resource-action',
            "sLang::partials.translate-button",
            "sLang::partials.resource-field-label",
        ] as $marker) {
            slang_assert_contains($marker, $tabs . "\n" . $general, 'Missing legacy resource tab marker: ' . $marker);
        }

        slang_assert_contains('templateVariables_', $templateVariables, 'Template variables must still render per-language tabs.');
        slang_assert_contains('data-slang-tv-surface', $templateVariables, 'Template variable tabs must expose the sLang TV adapter surface marker.');
        slang_assert_contains('data-slang-tv-row', slang_read('views/partials/tvResource.blade.php'), 'TV rows must expose the sLang TV adapter row marker.');
        slang_assert_contains('slang-resource-tab-page', $general, 'General resource tabs must expose a local style scope.');
        slang_assert_contains('slang-resource-tab-page', $templateVariables, 'Template variable resource tabs must expose a local style scope.');
        slang_assert_contains('slang-resource-tab-page', slang_read('views/resourceSettingsTab.blade.php'), 'Settings resource tab must expose a local style scope.');
        slang_assert_contains('<h2 class="tab">@lang(\'global.settings_general\')', $general, 'General tab title must keep exact class="tab" for legacy TabPane.');
        slang_assert_contains('<h2 class="tab">@lang(\'global.settings_templvars\')', $templateVariables, 'Template variable tab title must keep exact class="tab" for legacy TabPane.');
        slang_assert_contains('.slang-resource-tab-page .form-row .row-col', $tabs, 'Resource tab form-row styles must be scoped.');
        slang_assert_contains('.tab-row .slang-lang-badge', $tabs, 'Moved TabPane language badge styles must survive legacy tab title relocation.');
        slang_assert_contains('.slang-resource-tab-page .form-row {margin-bottom:0.25rem;}', $tabs, 'Resource tab form-row rhythm must match legacy custom.css.');
        slang_assert_contains('.slang-resource-tab-page .evo-ui-btn', $tabs, 'Resource tab buttons must have scoped local styles.');
        slang_assert_contains('.slang-resource-tab-page .evo-ui-btn--icon', $tabs, 'Resource tab icon buttons must have scoped local styles.');
        slang_assert((bool) preg_match('/\\.slang-resource-tab-page\\s+input\\[type=checkbox\\]/', $tabs), 'Checkbox styling must be scoped to sLang resource tabs.');
        slang_assert(!preg_match('/(^|\\n)\\s*input\\[type=checkbox\\]/', $tabs), 'Resource tabs must not style all manager checkboxes globally.');
        slang_assert(!preg_match('/(^|\\n)\\s*\\.evo-ui-btn\\s*\\{/', $tabs), 'Resource tabs must not style all evo-ui buttons globally.');
        slang_assert(!str_contains($tabs, 'form#mutate input[name="menuindex"]'), 'Resource tabs must not style the mutate form menu index globally.');
        slang_assert(!preg_match('/(^|\\n)\\s*\\.form-row\\s+\\.row-col/', $tabs), 'Resource tabs must not style all manager form rows globally.');
        slang_assert(!preg_match('/(^|\\n)\\s*\\.badge\\.bg-seigerit/', $tabs), 'Resource tabs must not style all manager language badges globally.');
        slang_assert(!str_contains($general, 'btn btn-light js_translate'), 'Resource translate buttons must not use legacy Bootstrap/fontawesome button markup.');
        slang_assert(!str_contains($general, 'style="width: calc(100% - 52px);"'), 'Resource General translated fields must not use inline width hacks.');
        slang_assert(!str_contains($general, 'onclick='), 'Resource General must route avoidable click handlers through data attributes.');
        slang_assert(!str_contains(slang_read('views/resourceSettingsTab.blade.php'), 'onclick='), 'Resource Settings must route avoidable click handlers through data attributes.');
        slang_assert(!str_contains($tabs, '<x-evo::table.livewire'), 'Legacy resource tab boundary must not instantiate evo-ui module tables.');
        slang_assert(!str_contains($general, 'data-evo-form'), 'Legacy resource tabs must not masquerade as evo-ui module forms.');
        slang_assert_contains('form#mutate', slang_read('docs/en/resource-bridge.md'), 'Resource bridge docs must document the Evolution form boundary.');
        slang_assert_contains('tpSettings.addTabPage', slang_read('docs/en/resource-bridge.md'), 'Resource bridge docs must document the TabPane boundary.');
        slang_assert_contains('window.sLangResourceTabs', slang_read('docs/en/resource-bridge.md'), 'Resource bridge docs must document the sLang resource adapter.');
    });
});

final class SlangHtmlStringStub
{
    public function __construct(private string $html) {}

    public function toHtml(): string
    {
        return $this->html;
    }
}

slang_group('document-translations', function (): void {
    slang_test('legacy dictionary output preserves inline HTML only in HTML content', function (): void {
        if (!class_exists(\Illuminate\Support\HtmlString::class)) {
            class_alias(SlangHtmlStringStub::class, \Illuminate\Support\HtmlString::class);
        }
        require_once slang_path('src/Support/DocumentTranslations.php');

        $template = <<<'HTML'
<!doctype html>
<p id="body">@lang('phrase')</p>
<p id="label" title=@lang('phrase') data-static="keep"></p>
<a id="link" href="@lang('address')">Link</a>
<script id="code">/* @lang('address') */</script>
HTML;
        $output = \Seiger\sLang\Support\DocumentTranslations::replace($template, [
            'phrase' => '<b>Bold</b><br><a href="/help?x=1&amp;y=2" target="_blank">Help</a> "quoted" &amp; text',
            'address' => 'https://example.test/',
        ]);
        $document = \Dom\HTMLDocument::createFromString($output, LIBXML_NOERROR, 'UTF-8');
        $body = $document->getElementById('body');
        $label = $document->getElementById('label');
        $link = $body->getElementsByTagName('a')->item(0);

        $prefix = explode('<p id="body">', $template, 2)[0];
        slang_assert(str_starts_with($output, $prefix), 'Template source around markers must be preserved.');
        slang_assert($body->getElementsByTagName('b')->length === 1, 'Allowed inline markup must render.');
        slang_assert($link->getAttribute('href') === '/help?x=1&y=2', 'Allowed link must keep its address.');
        slang_assert(!$link->hasAttribute('target'), 'Unapproved HTML attributes must be dropped.');
        slang_assert($label->getAttribute('title') === 'Bold Help "quoted" & text', 'Text attributes must keep one literal value.');
        slang_assert($label->getAttribute('data-static') === 'keep', 'Adjacent attributes must be preserved.');
        slang_assert($document->getElementById('link')->getAttribute('href') === '', 'URL attributes must not take dictionary values.');
        slang_assert($document->getElementById('code')->textContent === '/*  */', 'Script context must not take dictionary values.');
    });
});

slang_group('docs', function (): void {
    slang_test('old GitHub Pages docs are archived and standard multilingual docs are valid', function (): void {
        foreach ([
            'old_docs/pages/index.md',
            'old_docs/pages/getting-started.md',
            'old_docs/pages/management.md',
            'old_docs/pages/use-in-blade.md',
            'old_docs/_config.yml',
            'old_docs/assets/img/logo.svg',
            'docs/Images',
        ] as $file) {
            slang_assert(file_exists(slang_path($file)), 'Missing documentation archive item: ' . $file);
        }

        slang_assert(!is_dir(slang_path('ddox')), 'Custom ddox directory must not exist.');
        slang_assert(!is_dir(slang_path('docs/tasks')), 'Internal dIssues task artifacts must not live under docs.');
        slang_assert(!is_dir(slang_path('docs/ua')), 'Ukrainian docs must use uk, not ua.');

        $languages = ['uk', 'en', 'de', 'fr', 'pl'];
        $pages = [
            'README.md',
            'getting-started.md',
            'user-guide.md',
            'management-tabs.md',
            'configuration.md',
            'use-in-blade.md',
            'developer-guide.md',
            'reference.md',
            'frontend-guide.md',
            'resource-bridge.md',
            'troubleshooting.md',
            'release-checklist.md',
        ];

        foreach ($languages as $language) {
            foreach ($pages as $page) {
                slang_assert(is_file(slang_path('docs/' . $language . '/' . $page)), 'Missing localized docs file: docs/' . $language . '/' . $page);
            }
        }

        slang_assert(is_file(slang_path('docs/README.md')), 'Missing root dDocs package README.');
        slang_assert(is_file(slang_path('docs/checks/docs-check.php')), 'Missing local dDocs check runner.');
        slang_assert(is_dir(slang_path('docs/assets')), 'Missing dDocs assets directory.');

        foreach ($languages as $language) {
            foreach ($pages as $page) {
                $file = 'docs/' . $language . '/' . $page;
                $path = slang_path($file);
                $content = (string) file_get_contents($path);
                slang_assert(!str_contains($content, '{% raw %}'), 'dDocs copy must not contain Jekyll raw marker: ' . $file);
                slang_assert(!str_contains($content, '{% endraw %}'), 'dDocs copy must not contain Jekyll endraw marker: ' . $file);
                preg_match_all('/\[[^\]]+\]\(([^)]+)\)/', $content, $matches);

                foreach ($matches[1] as $target) {
                    if (
                        str_starts_with($target, 'http://')
                        || str_starts_with($target, 'https://')
                        || str_starts_with($target, 'mailto:')
                        || str_starts_with($target, '#')
                    ) {
                        continue;
                    }

                    $targetPath = strtok($target, '#') ?: '';
                    slang_assert($targetPath !== '', 'Empty Markdown link target in ' . $file);
                    slang_assert(
                        is_file(dirname($path) . '/' . $targetPath),
                        'Broken local Markdown link in ' . $file . ': ' . $target
                    );
                }
            }
        }

        foreach ([
            'SettingsPanel',
            'ModulePanel',
            'TranslatesTableData',
            'LanguageBridge',
            'CreateSLangTables',
            's_lang_default',
            's_lang_config',
            'config/translates/table.php',
            'tpSettings.addTabPage',
            'form#mutate',
            'window.sLangResourceTabs',
        ] as $signal) {
            $haystack = '';
            foreach ($languages as $language) {
                foreach ($pages as $page) {
                    $haystack .= "\n" . (string) file_get_contents(slang_path('docs/' . $language . '/' . $page));
                }
            }
            slang_assert_contains($signal, $haystack, 'Missing dDocs signal in localized docs: ' . $signal);
        }
    });
});

final class SlangDocFormSaveStub
{
    /** @var array<string, array<int, Closure>> */
    public static array $listeners = [];
    public static array $request = [];
    public static array $langContent = [];
    public static array $siteContentUpdates = [];
    public static array $siteContentFields = [];
    public static array $langConfig = ['uk', 'en'];
    public static array $permissions = [];
    public static array $resources = [];
    public static array $resourceGroups = [];
    public static array $tvTranslations = [];
    public static array $nativeTvWrites = [];
    public static array $languageTvs = [];
    public static array $tvs = [];

    public static function reset(array $request): void
    {
        self::$request = $request;
        self::$langContent = [];
        self::$siteContentUpdates = [];
        self::$langConfig = ['uk', 'en'];
        self::$permissions = ['access_permissions', 'save_document', 'new_document', 'edit_document'];
        self::$resources = [
            7 => new SlangDocFormSaveSiteContentStub(7),
            42 => new SlangDocFormSaveSiteContentStub(42),
            250 => new SlangDocFormSaveSiteContentStub(250),
        ];
        self::$resourceGroups = [];
        self::$tvTranslations = [];
        self::$nativeTvWrites = [];
        self::$languageTvs = [];
        self::$tvs = [];
        $_SESSION['mgrRole'] = 2;
        $_SESSION['mgrDocgroups'] = [3];
        request()->attributes = new SlangDocFormSaveAttributesStub();
    }

    public static function fire(string $event, array $params): void
    {
        foreach (self::$listeners[$event] ?? [] as $listener) {
            $listener($params);
        }
    }
}

final class SlangDocFormSaveRequestStub
{
    public SlangDocFormSaveAttributesStub $attributes;

    public function __construct()
    {
        $this->attributes = new SlangDocFormSaveAttributesStub();
    }

    public function isMethod(string $method): bool
    {
        return $method === 'POST';
    }

    public function post(): array
    {
        return SlangDocFormSaveStub::$request;
    }
}

final class SlangDocFormSaveAttributesStub
{
    private array $values = [];

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->values[$key]);
    }
}

final class SlangDocFormSaveLangStub
{
    public static ?\Seiger\sLang\sLang $routing = null;

    public static function __callStatic(string $method, array $arguments): mixed
    {
        return self::$routing->{$method}(...$arguments);
    }

    public static function langDefault(): string
    {
        return 'uk';
    }

    public static function langConfig(): array
    {
        return SlangDocFormSaveStub::$langConfig;
    }

    public static function langTvs(): array
    {
        return SlangDocFormSaveStub::$languageTvs;
    }

    public static function siteContentFields(): array
    {
        return SlangDocFormSaveStub::$siteContentFields;
    }
}

final class SlangDocFormSaveEvoStub
{
    public bool $frontend = true;
    public int $managerId = 12;

    public function isFrontend(): bool
    {
        return $this->frontend;
    }

    public string $locale = 'uk';
    public array $config = ['use_udperms' => 1];

    public function getLoginUserID(string $context): int
    {
        return $context === 'mgr' ? $this->managerId : 0;
    }

    public function hasPermission(string $permission, string $context): bool
    {
        return $context === 'mgr' && in_array($permission, SlangDocFormSaveStub::$permissions, true);
    }

    public function getConfig(string $key, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    public function setConfig(string $key, mixed $value): void
    {
        $this->config[$key] = $value;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function sendForward(int $id): never
    {
        throw new RuntimeException('Forward', $id);
    }

    public function sendErrorPage(bool $noEvent): never
    {
        throw new RuntimeException('Not found', 404);
    }
}

final class SlangDocFormSaveEventStub
{
    public static function listen(string $event, Closure $listener): void
    {
        SlangDocFormSaveStub::$listeners[$event][] = $listener;
    }
}

function request()
{
    static $request = null;

    return $request ??= new SlangDocFormSaveRequestStub();
}

function evo()
{
    static $evo = null;

    return $evo ??= new SlangDocFormSaveEvoStub();
}

function slang_docformsave_boot(): void
{
    static $booted = false;

    if ($booted) {
        return;
    }

    preg_match('/\$siteContentFields\s*=\s*\[([^\]]*)\]/', slang_read('src/sLang.php'), $match);
    preg_match_all("/'([a-z_]+)'/", $match[1] ?? '', $fields);
    slang_assert(count($fields[1]) > 0, 'Unable to read sLang::$siteContentFields.');
    SlangDocFormSaveStub::$siteContentFields = $fields[1];

    class_alias('SlangDocFormSaveRequestStub', 'Illuminate\Http\Request');
    class_alias('SlangDocFormSaveLangStub', 'Seiger\sLang\Facades\sLang');
    class_alias('SlangDocFormSaveEventStub', 'Event');

    require slang_path('tests/fixtures/docform-save-models.php');
    require slang_path('src/Support/ResourceTranslationAccess.php');
    require slang_path('src/Controllers/sLangController.php');
    require slang_path('plugins/sLangPlugin.php');
    $booted = true;
}

slang_group('docformsave', function (): void {
    $request = [
        'pagetitle' => 'Title',
        'uk_pagetitle' => 'Uk title',
        'uk_longtitle' => 'Uk long',
        'uk_published' => '1',
        'uk_parent' => '5',
        'uk_template' => '3',
        'uk_id' => '999',
        'uk_resource' => '250',
        'uk_lang' => 'en',
        'en_pagetitle' => 'English title',
    ];

    slang_test('plugin loads with stubbed environment and registers both save listeners', function (): void {
        slang_docformsave_boot();

        slang_assert(count(SlangDocFormSaveStub::$listeners['evolution.OnBeforeDocFormSave'] ?? []) === 1, 'Expected one OnBeforeDocFormSave listener.');
        slang_assert(count(SlangDocFormSaveStub::$listeners['evolution.OnDocFormSave'] ?? []) === 1, 'Expected one OnDocFormSave listener.');
    });

    slang_test('on doc form save only whitelisted default language fields reach site_content', function () use ($request): void {
        slang_docformsave_boot();
        SlangDocFormSaveStub::reset($request);

        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => 'upd', 'id' => 7]);

        slang_assert(count(SlangDocFormSaveStub::$siteContentUpdates) === 1, 'Expected one site_content update.');
        $update = SlangDocFormSaveStub::$siteContentUpdates[0];
        slang_assert($update['data'] === ['pagetitle' => 'Uk title', 'longtitle' => 'Uk long'], 'Only whitelisted fields must be written, got: ' . json_encode($update['data']));
        slang_assert($update['id'] === 7, 'Update must bind the saved document id.');
    });

    slang_test('site_content receives the original text bound to the saved resource', function (): void {
        $title = "L'atelier — ранок";
        $content = <<<'HTML'
<p data-path="assets\images">L'atelier — ранок</p>
HTML;
        SlangDocFormSaveStub::reset(['id' => '7', 'uk_pagetitle' => $title, 'uk_content' => $content]);
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => 'upd', 'id' => '42']);

        slang_assert(SlangDocFormSaveStub::$siteContentUpdates === [
            ['data' => ['pagetitle' => $title, 'content' => $content], 'id' => 42],
        ], 'Bind the original field values and the authorized integer ID from the core event.');
    });

    slang_test('on doc form save never writes published parent template or id from default language keys', function () use ($request): void {
        slang_docformsave_boot();
        SlangDocFormSaveStub::reset($request);

        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => 'upd', 'id' => 7]);

        $written = array_keys(SlangDocFormSaveStub::$siteContentUpdates[0]['data'] ?? []);
        foreach (['published', 'parent', 'template', 'id'] as $forbidden) {
            slang_assert(!in_array($forbidden, $written, true), 'Forbidden site_content column written: ' . $forbidden);
        }
    });

    slang_test('on doc form save skips site_content update when no whitelisted default language field is posted', function (): void {
        slang_docformsave_boot();
        SlangDocFormSaveStub::reset(['uk_published' => '1', 'uk_parent' => '5']);

        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => 'upd', 'id' => 7]);

        slang_assert(SlangDocFormSaveStub::$siteContentUpdates === [], 'site_content must not be updated without whitelisted fields.');
    });

    slang_test('on before doc form save writes nothing for a new document', function () use ($request): void {
        slang_docformsave_boot();
        SlangDocFormSaveStub::reset($request);

        SlangDocFormSaveStub::fire('evolution.OnBeforeDocFormSave', ['mode' => 'new', 'id' => 0]);

        slang_assert(SlangDocFormSaveStub::$langContent === [], 'Translations must not be written before the real id exists.');
    });

    slang_test('on before doc form save writes nothing for a new document even with a predicted id', function () use ($request): void {
        slang_docformsave_boot();
        SlangDocFormSaveStub::reset($request);

        SlangDocFormSaveStub::fire('evolution.OnBeforeDocFormSave', ['mode' => 'new', 'id' => 101]);

        slang_assert(SlangDocFormSaveStub::$langContent === [], 'Predicted id must not be used for translations.');
    });

    slang_test('on doc form save writes translations for a new document with the real id', function () use ($request): void {
        slang_docformsave_boot();
        SlangDocFormSaveStub::reset($request);

        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => 'new', 'id' => 250]);

        $byLang = [];
        foreach (SlangDocFormSaveStub::$langContent as $call) {
            slang_assert($call['id'] === 250, 'Translations must use the id from OnDocFormSave, got: ' . var_export($call['id'], true));
            $byLang[$call['lang']] = $call['fields'];
        }
        slang_assert(isset($byLang['uk'], $byLang['en']), 'Expected translations for every configured language.');
        slang_assert($byLang['en'] === ['pagetitle' => 'English title'], 'English translation fields mismatch.');
        slang_assert(($byLang['uk']['pagetitle'] ?? null) === 'Uk title', 'Default language translation must contain pagetitle.');
        slang_assert((SlangDocFormSaveStub::$siteContentUpdates[0]['id'] ?? null) === 250, 'The base fields must update the newly saved resource.');
    });

    slang_test('on doc form save does not leak a longer language prefix into a shorter language row', function (): void {
        slang_docformsave_boot();
        SlangDocFormSaveStub::reset([
            'en_pagetitle' => 'English title',
            'en_gb_pagetitle' => 'British title',
            'en_gb_longtitle' => 'British long',
        ]);
        SlangDocFormSaveStub::$langConfig = ['en', 'en_gb'];

        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => 'new', 'id' => 250]);

        $byLang = [];
        foreach (SlangDocFormSaveStub::$langContent as $call) {
            $byLang[$call['lang']] = $call['fields'];
        }
        slang_assert(($byLang['en'] ?? null) === ['pagetitle' => 'English title'], 'en row must contain only en_ fields, got: ' . json_encode($byLang['en'] ?? null));
        slang_assert(($byLang['en_gb'] ?? null) === ['pagetitle' => 'British title', 'longtitle' => 'British long'], 'en_gb row mismatch, got: ' . json_encode($byLang['en_gb'] ?? null));
    });

    slang_test('existing translations are written once after the save, using only editable fields', function () use ($request): void {
        SlangDocFormSaveStub::reset($request);

        $event = ['mode' => 'upd', 'id' => 42];
        SlangDocFormSaveStub::fire('evolution.OnBeforeDocFormSave', $event);
        slang_assert(SlangDocFormSaveStub::$langContent === [], 'Translations must wait until the resource save succeeds.');
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);

        slang_assert(SlangDocFormSaveStub::$langContent === [
            ['id' => 42, 'lang' => 'uk', 'fields' => ['pagetitle' => 'Uk title', 'longtitle' => 'Uk long']],
            ['id' => 42, 'lang' => 'en', 'fields' => ['pagetitle' => 'English title']],
        ], 'Only editable fields for the saved resource and its configured locales may be written.');
    });

    slang_test('resource translations require the actual resource ID and the permissions for its save mode', function () use ($request): void {
        SlangDocFormSaveStub::reset($request);

        foreach ([['id' => 0, 'mode' => 'upd'], ['id' => '7.5', 'mode' => 'upd'], ['id' => 999, 'mode' => 'upd'], ['id' => 7]] as $event) {
            SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        }
        slang_assert(SlangDocFormSaveStub::$langContent === [] && SlangDocFormSaveStub::$siteContentUpdates === [], 'An invalid resource ID or mode must leave translations untouched.');

        foreach (['save_document' => 'upd', 'edit_document' => 'upd', 'new_document' => 'new'] as $permission => $mode) {
            SlangDocFormSaveStub::reset($request);
            SlangDocFormSaveStub::$permissions = array_diff(SlangDocFormSaveStub::$permissions, [$permission]);
            SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => $mode, 'id' => 7]);
            slang_assert(SlangDocFormSaveStub::$langContent === [] && SlangDocFormSaveStub::$siteContentUpdates === [], "Saving without {$permission} must leave translations untouched.");
        }
    });

    slang_test('resource translations respect the saved resource groups', function () use ($request): void {
        SlangDocFormSaveStub::reset($request);
        SlangDocFormSaveStub::$resources[42]->privatemgr = 1;
        SlangDocFormSaveStub::$resourceGroups = [42 => [5], 7 => [3]];
        $event = ['mode' => 'upd', 'id' => 42];

        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        slang_assert(SlangDocFormSaveStub::$langContent === [] && SlangDocFormSaveStub::$siteContentUpdates === [], 'Access to a different resource must not grant access to the saved resource.');

        SlangDocFormSaveStub::fire('evolution.OnBeforeDocFormSave', $event);
        SlangDocFormSaveStub::$resources[42]->privatemgr = 0;
        SlangDocFormSaveStub::$resourceGroups[42] = [];
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        slang_assert(SlangDocFormSaveStub::$langContent === [], 'Preserve the access decision from before the save.');

        SlangDocFormSaveStub::$resources[42]->privatemgr = 1;
        SlangDocFormSaveStub::$resourceGroups[42] = [3];
        SlangDocFormSaveStub::fire('evolution.OnBeforeDocFormSave', $event);
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        slang_assert(count(SlangDocFormSaveStub::$langContent) === 2, 'A manager in the resource group can save translations.');

        SlangDocFormSaveStub::reset($request);
        SlangDocFormSaveStub::fire('evolution.OnBeforeDocFormSave', $event);
        SlangDocFormSaveStub::$resourceGroups[42] = [5];
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        slang_assert(SlangDocFormSaveStub::$langContent === [], 'Apply the saved groups even before the core refreshes the privacy flag.');
    });

    slang_test('translated TVs must be configured, assigned to the saved template and accessible', function (): void {
        SlangDocFormSaveStub::reset([
            'template' => '20',
            'en_content' => '<p><strong>Rich content</strong></p>',
            'tv1_uk' => '<p>Allowed TV</p>',
            'tv1_en' => ['One', 'Two'],
            'tv2_en' => 'Different group',
            'tv3_en' => 'Different template',
            'tv4_en' => 'Non-multilingual TV',
        ]);
        SlangDocFormSaveStub::$languageTvs = ['1', '2', '3'];
        SlangDocFormSaveStub::$tvs = [
            1 => ['templates' => [10], 'groups' => [3]],
            2 => ['templates' => [10], 'groups' => [5]],
            3 => ['templates' => [20], 'groups' => []],
            4 => ['templates' => [10], 'groups' => []],
        ];

        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', ['mode' => 'new', 'id' => 250]);
        slang_assert(SlangDocFormSaveStub::$langContent[0]['fields']['content'] === '<p><strong>Rich content</strong></p>', 'Permitted rich content must survive the save.');
        slang_assert(SlangDocFormSaveStub::$tvTranslations === [
            ['tmplvarid' => 1, 'contentid' => 250, 'lang' => 'uk', 'value' => '<p>Allowed TV</p>'],
            ['tmplvarid' => 1, 'contentid' => 250, 'lang' => 'en', 'value' => 'One||Two'],
        ], 'Only authorized TVs on the saved template may receive translations.');
        slang_assert(SlangDocFormSaveStub::$nativeTvWrites === [
            ['tmplvarid' => 1, 'contentid' => 250, 'value' => '<p>Allowed TV</p>'],
        ], 'Only the authorized default-language TV is copied back to Evolution.');
    });

    slang_test('menu flags require publish permission and access to the existing menu TVs', function (): void {
        SlangDocFormSaveStub::reset(['menu_main' => '1', 'menu_footer' => '1']);
        SlangDocFormSaveStub::$tvs = [
            1 => ['name' => 'menu_main', 'templates' => [], 'groups' => [5]],
        ];
        $event = ['mode' => 'upd', 'id' => 42];
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        slang_assert(SlangDocFormSaveStub::$nativeTvWrites === [], 'Resource editors need publish permission to update the menu flags.');

        SlangDocFormSaveStub::$permissions[] = 'publish_document';
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        slang_assert(SlangDocFormSaveStub::$nativeTvWrites === [], 'A restricted or missing menu TV must not be written by the publisher.');

        SlangDocFormSaveStub::$tvs[1]['groups'] = [3];
        SlangDocFormSaveStub::fire('evolution.OnDocFormSave', $event);
        slang_assert(SlangDocFormSaveStub::$nativeTvWrites === [
            ['tmplvarid' => 1, 'contentid' => 42, 'value' => '1'],
        ], 'A publisher with access to the menu TV can update the flag.');
    });
});

slang_group('regression-entrypoint', function (): void {
    slang_test('demo regression script remains available for database-backed smoke', function (): void {
        $script = slang_read('tests/regression/slang-demo-regression.php');

        foreach ([
            'assertDictionaryCrud',
            'assertBulkAutoTranslateEmptyColumn',
            'assertSettingsPanel',
            'assertObsoleteCleanup',
            'assertChoicesRenderCleanHtml',
            'SlangRegressionBulkTableData',
            'SlangRegressionCleanupController',
        ] as $marker) {
            slang_assert_contains($marker, $script, 'Missing regression script marker: ' . $marker);
        }

        slang_assert(is_file(slang_path('tests/demo-smoke.php')), 'Demo smoke runner must live with tests.');
        slang_assert(!is_file(slang_path('scripts/demo-smoke.php')), 'Demo smoke runner must not live in production scripts.');
    });

    slang_test('localized TV regression covers withTVs and whereTv on a real database', function (): void {
        $script = slang_read('tests/regression/localized-tv-regression.php');

        foreach (['tvAssertSelect', 'tvAssertWhere', 'tvCleanup', "'s_lang_tvs'", 'SKU-UK'] as $marker) {
            slang_assert_contains($marker, $script, 'Missing localized TV regression marker: ' . $marker);
        }
    });
});

require slang_path('tests/settings-access.php');
require slang_path('tests/dictionary-access.php');
require slang_path('tests/language-files.php');
require slang_path('tests/uri-routing.php');
require slang_path('tests/dictionary-schema.php');
require slang_path('tests/translation-tls.php');
require slang_path('tests/service-provider.php');

$failedCount = (int) ($GLOBALS['failed'] ?? 0);

if ($failedCount > 0) {
    exit(1);
}

echo "OK {$passed} tests\n";
