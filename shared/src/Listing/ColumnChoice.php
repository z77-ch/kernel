<?php

namespace Z77\Shared\Listing;

use Z77\Core\DI;

/**
 * The column chooser «Spalten» of a standard list (listing.md, backend-screen.md §4 table rule 7,
 * list-columns-bauplan): each backend user chooses per list which columns he sees; the choice is
 * stored with his account (`UserPreferences` map `list_columns`: list id → the HIDDEN ids) and
 * rendered by the server. No JavaScript (Rule 7): the button and the pop-up are the kernel partial
 * `partials/listColumns`, «Übernehmen» a page-mode POST to {@see ENDPOINT}, answered 303 back to
 * the list.
 *
 *   - {@see apply()} — what a controller that RENDERS a list calls around `{X}Listing::definition()`
 *     and then uses for everything (`readRequest()`, the search, the template). `definition()` itself
 *     stays pure: harnesses and non-request code call it;
 *   - {@see merge()} and {@see returnPath()} — the write rules of the endpoint
 *     (`SystemController::saveListColumnsAction()`), pure functions.
 */
final class ColumnChoice
{
    /** The shared endpoint the chooser posts to (module-backend's SystemController). */
    public const ENDPOINT = '/backend/system/system/save-list-columns';

    /**
     * $definition with the signed-in backend user's stored choice applied
     * ({@see ListDefinition::withHidden()} — the hidden ids, and the columns off by default the
     * choice shows); unchanged without a user service (a stateless route, a harness), without a
     * signed-in backend user, or without a choice (the default set: a column off by default stays
     * hidden).
     */
    public static function apply(ListDefinition $definition): ListDefinition
    {
        if (!DI::getInstance()->has('CurrentUserService')) {
            return $definition;
        }
        $preferences = DI::getCurrentUserService()->getPreferences();
        $hidden      = $preferences->hiddenListColumns($definition->id);

        return $hidden === null ? $definition : $definition->withHidden($hidden, $preferences->shownListColumns($definition->id));
    }

    /**
     * The new hidden set: (stored − offered) ∪ ((offered − optional) − show). The ids of columns
     * that exist only in another view of the same list (not offered by the rendered view) are kept
     * that way. An id in $show that was not offered changes nothing. A column off by default
     * ($optional) is never stored as hidden — unticked it is simply not shown ({@see mergeShown()}).
     *
     * @param list<string>|null $stored   the hidden ids stored so far (null = no choice)
     * @param list<string>      $offered  every choosable id of the rendered view
     * @param list<string>      $show     the ticked ones
     * @param list<string>      $optional the offered ids of columns off by default
     * @return list<string>
     */
    public static function merge(?array $stored, array $offered, array $show, array $optional = []): array
    {
        $keep = array_filter($stored ?? [], static fn(string $id) => !in_array($id, $offered, true));
        $hide = array_filter($offered, static fn(string $id) => !in_array($id, $show, true) && !in_array($id, $optional, true));

        return array_values(array_unique([...$keep, ...$hide]));
    }

    /**
     * The new SHOWN set of the columns off by default: (stored − offered) ∪ (optional ∩ show) — a
     * ticked optional column of the rendered view is shown, an unticked one is not, another view's
     * stay as stored.
     *
     * @param list<string> $stored   the shown ids stored so far
     * @param list<string> $offered  every choosable id of the rendered view
     * @param list<string> $show     the ticked ones
     * @param list<string> $optional the offered ids of columns off by default
     * @return list<string>
     */
    public static function mergeShown(array $stored, array $offered, array $show, array $optional): array
    {
        $keep = array_filter($stored, static fn(string $id) => !in_array($id, $offered, true));
        $show = array_filter($optional, static fn(string $id) => in_array($id, $offered, true) && in_array($id, $show, true));

        return array_values(array_unique([...$keep, ...$show]));
    }

    /**
     * Where «Übernehmen» returns to: $return when it is a local path below `/backend/` (no
     * backslash, no control character — no open redirect), else the backend
     * start. A column hidden NOW loses its search there (its key is its id — `f_…`), and when the
     * list was sorted by it ($sortedBy) the sort and its direction go too: shown again later, the
     * column comes back without them (list-columns-bauplan §2).
     *
     * @param list<string> $nowHidden the ids hidden by this save
     */
    public static function returnPath(mixed $return, array $nowHidden = [], ?string $sortedBy = null): string
    {
        if (!is_string($return) || !str_starts_with($return, '/backend/')
            || str_contains($return, '\\') || preg_match('/[\x00-\x1F\x7F]/', $return)) {
            return '/backend/';
        }
        [$path, $query] = array_pad(explode('?', $return, 2), 2, '');
        if ($query === '') {
            return $path;
        }
        parse_str($query, $params);
        foreach ($nowHidden as $id) {
            unset($params[$id]);
        }
        if ($sortedBy !== null && in_array($sortedBy, $nowHidden, true)) {
            unset($params['sort'], $params['dir']);
        }
        $query = http_build_query($params);

        return $query === '' ? $path : $path . '?' . $query;
    }
}
