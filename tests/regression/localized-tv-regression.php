<?php

declare(strict_types=1);

/**
 * Check withTVs() and whereTv() against a real Evolution database on any supported driver.
 *
 * Usage: php tests/regression/localized-tv-regression.php /path/to/demo/core
 */

use EvolutionCMS\Console;
use EvolutionCMS\Models\SiteTmplvar;
use EvolutionCMS\Models\SystemSetting;
use Illuminate\Support\Facades\DB;
use Seiger\sLang\Models\sLangContent;

$demoCore = realpath($argv[1] ?? dirname(__DIR__, 2) . '/../sArticles/demo/core');
if (!is_string($demoCore) || !is_file($demoCore . '/bootstrap.php')) {
    tvFail('Demo core not found. Pass /path/to/demo/core as first argument.');
}

define('EVO_API_MODE', true);
define('IN_MANAGER_MODE', true);
require $demoCore . '/bootstrap.php';
if (!defined('IN_INSTALL_MODE')) {
    define('IN_INSTALL_MODE', false);
}
new Console(evo(), app('events'), evo()->version());

try {
    $fixture = tvSeed();
    try {
        tvAssertSelect($fixture);
        tvAssertWhere($fixture);
    } finally {
        tvCleanup($fixture);
    }
} catch (Throwable $exception) {
    tvFail($exception->getMessage());
}

echo 'sLang localized TV regression OK (' . DB::connection()->getDriverName() . ')' . PHP_EOL;

/**
 * Create one resource with multilingual and single-language TVs, plus translations for uk and en.
 *
 * @return array{resource: int, tvs: array<string, int>, langTvs: string|null}
 */
function tvSeed(): array
{
    $resource = (int) DB::table('site_content')->insertGetId([
        'pagetitle' => 'sLang TV regression',
        'alias' => 'slang-tv-regression-' . bin2hex(random_bytes(4)),
        'published' => 1,
        'deleted' => 0,
        'content' => '',
    ]);

    $tvs = [];
    foreach (['slang_reg_color', 'slang_reg_price', 'slang_reg_note', 'slang_reg_sku'] as $name) {
        $tv = new SiteTmplvar();
        $tv->type = 'text';
        $tv->name = $name;
        $tv->caption = $name;
        $tv->description = '';
        $tv->elements = '';
        $tv->default_text = '';
        $tv->save();
        $tvs[$name] = (int) $tv->id;
    }

    $base = ['slang_reg_color' => 'red', 'slang_reg_price' => '10', 'slang_reg_note' => 'base note', 'slang_reg_sku' => 'SKU-1'];
    foreach ($base as $name => $value) {
        DB::table('site_tmplvar_contentvalues')->insert(['tmplvarid' => $tvs[$name], 'contentid' => $resource, 'value' => $value]);
    }

    $translations = [
        ['uk', 'slang_reg_color', 'chervonyi'],
        ['uk', 'slang_reg_price', '25'],
        ['en', 'slang_reg_note', ''],
        // A blank translation over a numeric base must not break numeric comparisons (PostgreSQL cannot cast '').
        ['en', 'slang_reg_price', ''],
        // A stale row for a TV that is not configured as multilingual must stay invisible.
        ['uk', 'slang_reg_sku', 'SKU-UK'],
    ];
    foreach ($translations as [$lang, $name, $value]) {
        DB::table('s_lang_tmplvar_contentvalues')->insert(['lang' => $lang, 'tmplvarid' => $tvs[$name], 'contentid' => $resource, 'value' => $value]);
    }

    foreach (['uk', 'en', 'de'] as $lang) {
        DB::table('s_lang_content')->insert(['resource' => $resource, 'lang' => $lang, 'pagetitle' => 'TV regression ' . $lang, 'introtext' => '', 'content' => '']);
    }

    $langTvs = SystemSetting::query()->where('setting_name', 's_lang_tvs')->value('setting_value');
    $multilingual = [$tvs['slang_reg_color'], $tvs['slang_reg_price'], $tvs['slang_reg_note']];
    SystemSetting::query()->upsert(
        [['setting_name' => 's_lang_tvs', 'setting_value' => implode(',', $multilingual)]],
        ['setting_name'],
        ['setting_value']
    );

    return ['resource' => $resource, 'tvs' => $tvs, 'langTvs' => $langTvs];
}

/**
 * @param array{resource: int, tvs: array<string, int>, langTvs: string|null} $fixture
 */
function tvAssertSelect(array $fixture): void
{
    $names = ['slang_reg_color', 'slang_reg_price', 'slang_reg_note', 'slang_reg_sku', 'slang_reg_missing'];
    $row = static fn (string $lang): array => sLangContent::lang($lang)->withTVs($names)
        ->where('s_lang_content.resource', $fixture['resource'])->firstOrFail()->toArray();

    $uk = $row('uk');
    tvSame('chervonyi', $uk['slang_reg_color'], 'uk must read the translated multilingual TV.');
    tvSame('25', $uk['slang_reg_price'], 'uk must read the translated price.');
    tvSame('base note', $uk['slang_reg_note'], 'uk without a translation must fall back to the base value.');
    tvSame('SKU-1', $uk['slang_reg_sku'], 'A TV outside s_lang_tvs must ignore stale translations.');
    tvSame(null, $uk['slang_reg_missing'], 'An unknown TV must select NULL.');

    $en = $row('en');
    tvSame('red', $en['slang_reg_color'], 'en without a translation must fall back to the base value.');
    tvSame('', $en['slang_reg_note'], 'An empty translation must stay empty, as on the frontend.');
    tvSame('', $en['slang_reg_price'], 'A blank translation over a numeric base must stay blank.');

    $de = $row('de');
    tvSame('red', $de['slang_reg_color'], 'de must fall back to the base value.');
    tvSame('10', $de['slang_reg_price'], 'de must fall back to the base price.');

    echo 'withTVs() reads the row language: OK' . PHP_EOL;
}

/**
 * @param array{resource: int, tvs: array<string, int>, langTvs: string|null} $fixture
 */
function tvAssertWhere(array $fixture): void
{
    $matches = static fn (string $lang, string $name, mixed $value, string $operator = '='): bool => sLangContent::lang($lang)
        ->whereTv($name, $value, $operator)
        ->where('s_lang_content.resource', $fixture['resource'])
        ->exists();

    tvSame(true, $matches('uk', 'slang_reg_color', 'chervonyi'), 'uk must match its translation.');
    tvSame(false, $matches('uk', 'slang_reg_color', 'red'), 'uk must not match the base value it overrides.');
    tvSame(true, $matches('de', 'slang_reg_color', 'red'), 'de must match the base value.');
    tvSame(false, $matches('de', 'slang_reg_color', 'chervonyi'), 'de must not match the uk translation.');
    tvSame(true, $matches('uk', 'slang_reg_color', 'red', '!='), 'uk must compare != against its translation.');
    tvSame(true, $matches('uk', 'slang_reg_color', 'cherv', 'like'), 'uk must apply LIKE to its translation.');
    tvSame(true, $matches('uk', 'slang_reg_color', ['chervonyi', 'blue']), 'uk must apply IN to its translation.');
    tvSame(true, $matches('uk', 'slang_reg_price', 20, '>'), 'uk must compare numbers against its translation.');
    tvSame(false, $matches('de', 'slang_reg_price', 20, '>'), 'de must compare numbers against the base value.');
    tvSame(true, $matches('en', 'slang_reg_note', ''), 'en must match its empty translation.');
    tvSame(false, $matches('en', 'slang_reg_price', 5, '>'), 'A blank translation must not match a numeric comparison.');
    tvSame(false, $matches('en', 'slang_reg_price', 50, '<'), 'A blank translation must match neither as zero nor as the base value.');
    tvSame(false, $matches('en', 'slang_reg_price', 0, '<='), 'A blank translation must not compare as zero.');
    tvSame(true, $matches('de', 'slang_reg_price', 5, '>='), 'A numeric base value must still match.');
    tvSame(false, $matches('uk', 'slang_reg_sku', 'SKU-UK'), 'A TV outside s_lang_tvs must ignore stale translations.');
    tvSame(true, $matches('uk', 'slang_reg_sku', 'SKU-1'), 'A TV outside s_lang_tvs must match the base value.');
    tvSame(false, $matches('uk', 'slang_reg_missing', ''), 'An unknown TV must not match.');

    $listed = sLangContent::lang('uk')->withTVs(['slang_reg_color'])
        ->whereTv('slang_reg_price', 20, '>')
        ->where('s_lang_content.resource', $fixture['resource'])
        ->pluck('slang_reg_color')->all();
    tvSame(['chervonyi'], $listed, 'withTVs() and whereTv() must combine in one query.');

    echo 'whereTv() compares the row language: OK' . PHP_EOL;
}

/**
 * @param array{resource: int, tvs: array<string, int>, langTvs: string|null} $fixture
 */
function tvCleanup(array $fixture): void
{
    DB::table('s_lang_tmplvar_contentvalues')->where('contentid', $fixture['resource'])->delete();
    DB::table('site_tmplvar_contentvalues')->where('contentid', $fixture['resource'])->delete();
    DB::table('s_lang_content')->where('resource', $fixture['resource'])->delete();
    DB::table('site_tmplvars')->whereIn('id', $fixture['tvs'])->delete();
    DB::table('site_content')->where('id', $fixture['resource'])->delete();

    if ($fixture['langTvs'] === null) {
        SystemSetting::query()->where('setting_name', 's_lang_tvs')->delete();
    } else {
        SystemSetting::query()->where('setting_name', 's_lang_tvs')->update(['setting_value' => $fixture['langTvs']]);
    }
}

function tvSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . '.');
    }
}

function tvFail(string $message): never
{
    fwrite(STDERR, 'sLang localized TV regression failed: ' . $message . PHP_EOL);
    exit(1);
}
