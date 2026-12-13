<?php namespace Seiger\sLang\Models;

use EvolutionCMS\Facades\UrlProcessor;
use Illuminate\Database\Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Seiger\sLang\Facades\sLang;
use Seiger\sLang\Support\TreeCollection;

/**
 * @property int $resource
 * @property string|null $content
 * @property string|null $content_orig
 * @property bool $isExternalLink
 * @property string $fullLink
 * @method static \Illuminate\Database\Eloquent\Builder<self> query()
 * @method static \Illuminate\Database\Eloquent\Builder<self> withoutGlobalScope(string $scope)
 */
class sLangContent extends Eloquent\Model
{
    protected $table = 's_lang_content';
    protected $fillable = ['resource', 'lang', 'pagetitle', 'longtitle', 'description', 'introtext', 'content', 'menutitle', 'seotitle', 'seodescription'];

    /**
     * Add the language and template variable fields to the query.
     *
     * @param Builder<self> $query The query builder instance
     * @param string $locale The language locale
     * @param array<int, string> $tvNames The array of template variable names
     * @return Builder<self> The modified query builder instance
     *
     * @deprecated since 1.0.8
     * TODO: REMOVE IN v1.2
     */
    public function scopeLangAndTvs(Builder $query, string $locale, array $tvNames = []): Builder
    {
        $query = $this->scopeLang($query, $locale);
        return $this->scopeWithTVs($query, $tvNames);
    }

    /**
     * Limit the query to a specific language. Falls back to evo()->getLocale() when locale is not provided.
     */
    /**
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeLang(Builder $query, ?string $locale = null): Builder
    {
        $query = $query->withoutGlobalScope('language');
        $locale = static::resolveLocale($locale);
        $this->applyContentSelects($query);
        return $query->where('lang', '=', $locale);
    }

    /**
     * Append template variable fields while preserving base selects.
     */
    /**
     * @param Builder<self> $query
     * @param array<int, string> $tvNames
     * @return Builder<self>
     */
    public function scopeWithTVs(Builder $query, array $tvNames = []): Builder
    {
        $this->applyContentSelects($query);
        return $this->scopeSelectTvs($query, $tvNames);
    }

    /**
     * Select each resource's TV value under an alias matching the TV name.
     *
     * Multilingual TVs return the translation for the row's language and fall back to the
     * resource's base value when that language has none. The lookup binds the name as a value.
     * The alias must be a single identifier made of letters, combining marks, numbers,
     * underscores, dollar signs, or hyphens.
     *
     * @param Builder<self> $query The resource query to extend.
     * @param array<int, string> $tvNames The TV names to select.
     * @return Builder<self> The resource query with the requested TV columns.
     * @throws InvalidArgumentException If a TV name cannot be used as an alias.
     */
    public function scopeSelectTvs(Builder $query, array $tvNames = []): Builder
    {
        foreach ($tvNames as $tvName) {
            if (!is_string($tvName) || preg_match('/\A[\p{L}\p{M}\p{N}_$-]+\z/u', $tvName) !== 1) {
                throw new InvalidArgumentException('TV names must contain only letters, combining marks, numbers, underscores, dollar signs, or hyphens.');
            }
        }

        $baseQuery = $query->getQuery();
        $translatable = $this->translatableTvIds();
        foreach ($tvNames as $tvName) {
            $tvValues = $baseQuery->newQuery();
            $value = $this->joinTvValue($tvValues, $tvName, $translatable);
            $query->selectSub($tvValues->select($value)->limit(1), $tvName);
        }

        return $query;
    }

    /**
     * Adds conditions to the query to filter for active items.
     *
     * @param Builder<self> $query The database query builder instance
     * @return Builder<self> The modified query builder instance
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('published', '1')->where('deleted', '0');
    }

    /**
     * Performs a search on the query based on the search term.
     *
     * @return Builder The modified query builder instance.
     */
    /**
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeSearch(Builder $query): Builder
    {
        $request = request();
        if (!$request instanceof Request || !$request->has('search')) {
            return $query;
        }

        $fields = collect(['pagetitle', 'longtitle']);

        $searchTerms = Str::of((string) $request->input('search'))
            ->stripTags()
            ->replaceMatches('/[^\p{L}\p{N}\@\.!#$%&\'*+-\/=?^_`{|}~]/iu', ' ') // allowed symbol in email
            ->replaceMatches('/(\s){2,}/', '$1') // removing extra spaces
            ->trim()->explode(' ')
            ->filter(fn($word) => mb_strlen($word) > 2);

        if ($searchTerms->isEmpty()) {
            return $query;
        }

        $table = $this->getTable();
        $selectExpressions = [];
        $bindings = [];

        foreach ($searchTerms as $word) {
            foreach ($fields as $field) {
                $selectExpressions[] = "(CASE WHEN `{$table}`.`{$field}` LIKE ? THEN 1 ELSE 0 END)";
                $bindings[] = "%{$word}%";
            }
        }

        $pointsSql = empty($selectExpressions) ? '0' : implode(' + ', $selectExpressions);

        $query->selectRaw('*, (' . $pointsSql . ') as points', $bindings);
        $query->where(function ($query) use ($searchTerms, $fields) {
            foreach ($searchTerms as $word) {
                foreach ($fields as $field) {
                    $query->orWhere($field, 'like', "%{$word}%");
                }
            }
        });
        $query->orderByDesc('points');

        return $query;
    }

    /**
     * Add a WHERE clause to filter by a Template Variable (TV) value using EXISTS.
     *
     * Multilingual TVs are compared by the translation for the row's language, or by the
     * resource's base value when that language has none.
     *
     * This approach avoids JOIN-driven row multiplication and therefore does not require GROUP BY
     * to de-duplicate results. It is compatible with MySQL 8.0+, MariaDB 10.5+, PostgreSQL 10+,
     * and SQLite 3.25+.
     *
     * Supported operators:
     * - Equality: =, !=, <>
     * - Pattern: like, not like (auto-wraps value with % if no wildcard is present)
     * - Numeric: >, <, >=, <= (casts TV value to a numeric type per DB driver; blank values never match)
     * - Arrays: value as array -> WHERE IN (operator is ignored)
     *
     * @param Builder<self> $query The Eloquent query builder instance.
     * @param string  $name The TV name to filter by.
     * @param mixed   $value The value to filter by (scalar or array).
     * @param string  $operator The comparison operator (=, >, <, >=, <=, !=, <>, like, not like).
     * @return Builder<self> The modified query builder instance.
     */
    public function scopeWhereTv(Builder $query, string $name, $value, string $operator = '='): Builder
    {
        $op = strtolower(trim($operator));

        $translatable = $this->translatableTvIds();
        $query->whereExists(function (QueryBuilder $sub) use ($name, $value, $op, $translatable) {
            $tvValue = $this->joinTvValue($sub->select(DB::raw('1')), $name, $translatable);

            // Arrays => IN (operator ignored).
            if (is_array($value)) {
                $sub->whereIn($tvValue, $value);
                return;
            }

            // LIKE operators.
            if ($op === 'like' || $op === 'not like') {
                $likeValue = (string)$value;
                if (strpos($likeValue, '%') === false) {
                    $likeValue = '%' . $likeValue . '%';
                }
                $sub->where($tvValue, $op, $likeValue);
                return;
            }

            // Numeric comparisons (cast column to numeric across supported DB drivers).
            // A blank value becomes NULL and never matches; PostgreSQL cannot cast '' to NUMERIC.
            if (in_array($op, ['>', '<', '>=', '<='], true)) {
                $numeric = 'nullif(trim(' . $tvValue->getValue($sub->getGrammar()) . "), '')";
                $castExpr = $this->tvNumericCastExpression($numeric);
                $sub->whereRaw($castExpr . ' ' . $op . ' ?', [(float)$value]);
                return;
            }

            // Default: equality / inequality and any other supported operator.
            // Normalize '!=' and '<>' both are fine across DBs, keep as provided (normalized).
            if ($op === '!=') {
                $op = '<>';
            }

            $sub->where($tvValue, $op, $value);
        });

        return $query;
    }

    /**
     * Retrieves the menu title attribute.
     *
     * This method returns the value of the menu title attribute for the current instance.
     * If the menu title attribute is empty, it falls back to the original menu title value (menutitle_orig).
     * If both the menu title attribute and the original menu title value are empty, it falls back to the
     * current page title attribute (pagetitle), or the original page title value (pagetitle_orig) if empty.
     * If both the menu title attribute, original menu title value, and the page title attribute are empty, it
     * returns an empty string.
     *
     * @return string The menu title attribute value
     */
    public function getMenutitleAttribute()
    {
        $menutitle_orig = $this->menutitle_orig ?? '';
        $pagetitle_orig = $this->pagetitle_orig ?? '';
        $menutitle = empty($this->attributes['menutitle']) ? $menutitle_orig : $this->attributes['menutitle'];
        $pagetitle = empty($this->pagetitle) ? $pagetitle_orig : $this->pagetitle;
        return empty($menutitle) ? $pagetitle : $menutitle;
    }

    /**
     * Get the full link attribute for the resource.
     *
     * @return string The full link attribute
     */
    public function getFullLinkAttribute()
    {
        if (($this->type ?? '') === 'reference') {
            $target = trim((string)($this->content ?: $this->content_orig ?: ''));
            if ($target !== '') {
                return $this->normalizeReferenceTarget($target);
            }
        }

        $base_url = UrlProcessor::makeUrl($this->resource);
        if (str_starts_with($base_url, '/')) {
            $base_url = EVO_SITE_URL . ltrim($base_url, '/');
        }
        return $base_url;
    }

    /**
     * Build HTML link attributes for frontend navigation.
     *
     * Keeps resource-defined link attributes and appends a safe "_blank" target
     * for external HTTP(S) URLs when no explicit target is already set.
     */
    public function getLinkAttributesAttribute(): string
    {
        $attributes = trim((string)($this->attributes['link_attributes'] ?? ''));

        if (!$this->isExternalLink) {
            return $attributes;
        }

        if (!preg_match('/\btarget\s*=/i', $attributes)) {
            $attributes = trim($attributes . ' target="_blank"');
        }

        if (
            str_contains($attributes, 'target="_blank"')
            || str_contains($attributes, "target='_blank'")
            || preg_match('/\btarget\s*=\s*_blank\b/i', $attributes)
        ) {
            if (!preg_match('/\brel\s*=/i', $attributes)) {
                $attributes = trim($attributes . ' rel="noopener noreferrer"');
            }
        }

        return $attributes;
    }

    /**
     * Determine whether the resolved link points to an external HTTP(S) host.
     */
    public function getIsExternalLinkAttribute(): bool
    {
        $url = (string)$this->fullLink;
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));

        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $linkHost = strtolower((string)parse_url($url, PHP_URL_HOST));
        $siteHost = strtolower((string)parse_url(evo()->getConfig('site_url', EVO_SITE_URL), PHP_URL_HOST));

        return $linkHost !== '' && $siteHost !== '' && $linkHost !== $siteHost;
    }

    /**
     * Applies base selects and joins required for language-aware scopes.
     */
    /**
     * @template TModel of self
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    protected function applyContentSelects(Builder $query): Builder
    {
        $eloquentQuery = $query->getQuery();

        if (empty($eloquentQuery->columns)) {
            // Select all columns except id to avoid duplicate when adding resource as id
            // Use explicit column list with aliases for fields that need to be accessible without table prefix
            $query->select([
                's_lang_content.resource as id',
                's_lang_content.resource',
                's_lang_content.lang',
                's_lang_content.pagetitle as pagetitle',
                's_lang_content.longtitle as longtitle',
                's_lang_content.description as description',
                's_lang_content.introtext as introtext',
                's_lang_content.content as content',
                's_lang_content.menutitle as menutitle',
                's_lang_content.seotitle',
                's_lang_content.seodescription',
                's_lang_content.created_at',
                's_lang_content.updated_at'
            ]);
        } else {
            // Check if 'id' alias already exists to avoid duplicate
            $hasIdAlias = false;
            foreach ($eloquentQuery->columns as $column) {
                if (is_string($column) && (str_contains($column, ' as `id`') || str_contains($column, ' as id'))) {
                    $hasIdAlias = true;
                    break;
                }
            }

            if (!$hasIdAlias) {
                $query->addSelect('s_lang_content.resource as id');
            }

            // Add aliases for fields that need to be accessible without table prefix
            // Only add if they don't already exist with alias
            $fieldsToAlias = ['pagetitle', 'longtitle', 'description', 'introtext', 'content', 'menutitle'];
            foreach ($fieldsToAlias as $field) {
                $hasAlias = false;
                foreach ($eloquentQuery->columns as $column) {
                    if (is_string($column) && str_contains($column, $field . ' as ' . $field)) {
                        $hasAlias = true;
                        break;
                    }
                }
                if (!$hasAlias) {
                    $query->addSelect('s_lang_content.' . $field . ' as ' . $field);
                }
            }
        }

        if (!$this->hasSiteContentJoin($eloquentQuery->joins ?? [])) {
            $query->leftJoin('site_content', 's_lang_content.resource', '=', 'site_content.id');
        }

        $query->addSelect(
            'site_content.parent as parent_id',
            'site_content.menuindex as menuindex',
            'site_content.hidemenu as hidemenu',
            'site_content.isfolder as isfolder',
            'site_content.template as template',
            'site_content.type as type',
            'site_content.link_attributes as link_attributes',
            'site_content.pagetitle as pagetitle_orig',
            'site_content.longtitle as longtitle_orig',
            'site_content.description as description_orig',
            'site_content.introtext as introtext_orig',
            'site_content.content as content_orig',
            'site_content.menutitle as menutitle_orig',
            'site_content.pub_date as pub_date_orig'
        );

        return $query;
    }

    /**
     * Normalize a reference target into a navigable URL.
     *
     * Supports raw document IDs and internal Evo URL tags, preserves absolute
     * URLs with an explicit scheme, keeps anchor/query-only targets unchanged,
     * and expands relative paths against the site base URL.
     */
    protected function normalizeReferenceTarget(string $target): string
    {
        if (preg_match('@^[1-9]\d*$@', $target)) {
            $target = UrlProcessor::makeUrl((int)$target);
        } elseif (str_contains($target, '[~')) {
            $target = UrlProcessor::rewriteUrls($target);
        }

        if (preg_match('@^[a-z][a-z0-9+\-.]*:@i', $target)) {
            return $target;
        }

        if (str_starts_with($target, '/')) {
            return EVO_SITE_URL . ltrim($target, '/');
        }

        if (str_starts_with($target, '#') || str_starts_with($target, '?')) {
            return $target;
        }

        return rtrim(EVO_SITE_URL, '/') . '/' . ltrim($target, '/');
    }

    /**
     * Detect whether site_content join has already been added.
     */
    /**
     * @param array<int, mixed> $joins
     */
    protected function hasSiteContentJoin(array $joins): bool
    {
        foreach ($joins as $join) {
            if (($join->table ?? null) === 'site_content') {
                return true;
            }
        }

        return false;
    }

    /**
     * Detect whether TV join with the given alias has already been added.
     */
    /**
     * @param array<int, mixed> $joins
     */
    protected function hasTvJoin(array $joins, string $alias): bool
    {
        foreach ($joins as $join) {
            $table = $join->table ?? '';

            // Check if table is exactly the alias
            if ($table === $alias) {
                return true;
            }

            // Check for "table as alias" format (with or without backticks and table prefix)
            // Pattern: table_name as alias or `prefix_table_name` as `alias`
            if (preg_match('/\s+as\s+`?' . preg_quote($alias, '/') . '`?/i', $table)) {
                return true;
            }

            // Check if table ends with the alias (for prefixed tables without backticks)
            if (str_ends_with($table, ' as ' . $alias) || str_ends_with($table, ' AS ' . $alias)) {
                return true;
            }

            // Check the alias property if it exists
            if (isset($join->alias) && $join->alias === $alias) {
                return true;
            }

            // Check if the table string contains the alias (for cases where Laravel stores full SQL)
            // Look for patterns like: site_tmplvar_contentvalues as tv_values_price
            $prefix = DB::getTablePrefix();
            $patterns = [
                $prefix . 'site_tmplvar_contentvalues as ' . $alias,
                $prefix . 'site_tmplvars as ' . $alias,
                'site_tmplvar_contentvalues as ' . $alias,
                'site_tmplvars as ' . $alias,
            ];

            foreach ($patterns as $pattern) {
                if (str_contains($table, $pattern)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve the locale used by language-aware scopes.
     */
    protected static function resolveLocale(?string $locale): string
    {
        $locale = $locale ?? (function_exists('evo') ? (string)evo()->getLocale() : '');

        if ($locale === '' && function_exists('evo')) {
            $locale = (string)evo()->getConfig('lang', 'uk');
        }

        if ($locale === '') {
            $locale = 'uk';
        }

        $underscorePos = strpos($locale, '_');
        if ($underscorePos !== false) {
            $locale = substr($locale, 0, $underscorePos);
        }

        return strtolower($locale);
    }

    /**
     * Join the named TV's values for each row to a TV subquery and return the value it shows.
     *
     * Like the frontend document, a translation counts only for TVs configured as multilingual;
     * an absent translation falls back to the resource's base value.
     *
     * @param QueryBuilder $tvValues A subquery correlated with the outer s_lang_content row.
     * @param string $name The TV name.
     * @param array<int, int> $translatable IDs of the TVs configured as multilingual.
     * @return Expression The SQL expression that yields the TV value.
     */
    protected function joinTvValue(QueryBuilder $tvValues, string $name, array $translatable): Expression
    {
        $resource = $this->qualifyColumn('resource');
        $tvValues->from('site_tmplvars as stv')
            ->leftJoin('site_tmplvar_contentvalues as stvc', function (JoinClause $join) use ($resource) {
                $join->on('stvc.tmplvarid', '=', 'stv.id')->on('stvc.contentid', '=', $resource);
            })
            ->where('stv.name', '=', $name);

        $grammar = $tvValues->getGrammar();
        $value = $grammar->wrap('stvc.value');

        if ($translatable) {
            $lang = $this->qualifyColumn('lang');
            $tvValues->leftJoin('s_lang_tmplvar_contentvalues as sltc', function (JoinClause $join) use ($resource, $lang, $translatable) {
                $join->on('sltc.tmplvarid', '=', 'stv.id')
                    ->on('sltc.contentid', '=', $resource)
                    ->on('sltc.lang', '=', $lang)
                    ->whereIn('sltc.tmplvarid', $translatable);
            });
            $value = 'coalesce(' . $grammar->wrap('sltc.value') . ', ' . $value . ')';
        }

        return new Expression($value);
    }

    /**
     * IDs of the TVs configured as multilingual in s_lang_tvs.
     *
     * @return array<int, int>
     */
    protected function translatableTvIds(): array
    {
        return array_values(array_filter(array_map('intval', sLang::langTvs()), static fn (int $id) => $id > 0));
    }

    /**
     * Build a cross-database numeric cast expression for a TV value column.
     *
     * Note:
     * - MySQL/MariaDB: DECIMAL is appropriate.
     * - PostgreSQL: NUMERIC is appropriate.
     * - SQLite: REAL is the pragmatic choice (SQLite uses dynamic typing / affinity).
     *
     * @param string $value Compiled SQL expression for the TV value.
     * @return string SQL expression casting the value to a numeric type.
     */
    protected function tvNumericCastExpression(string $value): string
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'pgsql'  => "CAST($value AS NUMERIC(10,2))",
            'sqlite' => "CAST($value AS REAL)",
            'mysql', 'mariadb' => "CAST($value AS DECIMAL(10,2))",
            default => "CAST($value AS DECIMAL(10,2))",
        };
    }

    /**
     * Register the default language scope for the model.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('language', function (Builder $builder) {
            $model = new self();
            $locale = static::resolveLocale(null);
            $model->applyContentSelects($builder);
            $builder->where($model->getTable() . '.lang', '=', $locale);
        });
    }

    /**
     * Create a new Eloquent Collection instance.
     *
     * @param array<int, static> $models
     * @return TreeCollection<static>
     */
    public function newCollection(array $models = []): Eloquent\Collection
    {
        return new TreeCollection($models);
    }
}
