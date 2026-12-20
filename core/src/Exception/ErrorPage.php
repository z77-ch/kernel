<?php
namespace Z77\Core\Exception;

use Z77\Core\Bootstrap;
use Z77\Core\Controller\ControllerHandler;
use Z77\Core\DI;
use Z77\Core\Http\Response\HtmlResponse;

/**
 * The HTML a person sees instead of a page (routing.md «error pages»). ExceptionHandler decides
 * status, format and headers; this class only answers the markup. Two kinds:
 *
 *   - the WEBSITE's 404: the default module's `{defaultGroup}\ErrorController`, method `notFound` —
 *     its layout with the menu, its template, so a project overrides it like any other page. Rendered
 *     as a stateless request: no session, no signed-in person, nothing of the requested address;
 *   - the PLAIN page for everything else: 400, 500, an address in a view area that is not public (the
 *     backend — no menu, no data, the same for everybody), an installation without a website, and a
 *     404 page that failed. One template, no layout, no service needed:
 *     `override/z77/shared/res/view/templates/errorPage.tpl.php`, else the kernel's own. Found by its
 *     fixed path, not through the FileFinder: the config that one reads may be what is broken.
 *
 * Never throws. An empty string says that not even the plain page could be read; the caller has one
 * last sentence of its own.
 */
final class ErrorPage
{
    private const TEMPLATE = '/res/view/templates/errorPage.tpl.php';

    /** In the code, not in the dictionaries: the plain page reads nothing that could be missing. */
    private const TEXTS = [
        'de' => [
            'label' => 'Fehler',
            'home'  => 'Zur Startseite',
            'area'  => 'Zur Übersicht',
            'short' => [400 => 'Ungültige Adresse.', 404 => 'Nicht gefunden.', 500 => 'Es ist ein Fehler aufgetreten.'],
            400     => ['Diese Adresse ist ungültig', 'Bitte prüfen Sie die Schreibweise der Adresse oder beginnen Sie auf der Startseite.'],
            404     => ['Diese Seite gibt es nicht', 'Vielleicht ist die Adresse falsch geschrieben, oder die Seite wurde verschoben oder gelöscht.'],
            500     => ['Es ist ein Fehler aufgetreten', 'Die Seite kann im Moment nicht angezeigt werden. Bitte versuchen Sie es in ein paar Minuten noch einmal.'],
        ],
        'en' => [
            'label' => 'Error',
            'home'  => 'To the home page',
            'area'  => 'To the overview',
            'short' => [400 => 'Invalid address.', 404 => 'Not found.', 500 => 'An error occurred.'],
            400     => ['This address is not valid', 'Please check the spelling of the address or start on the home page.'],
            404     => ['This page does not exist', 'The address may be misspelled, or the page has been moved or deleted.'],
            500     => ['An error occurred', 'The page cannot be shown at the moment. Please try again in a few minutes.'],
        ],
        'fr' => [
            'label' => 'Erreur',
            'home'  => 'Vers la page d’accueil',
            'area'  => 'Vers l’aperçu',
            'short' => [400 => 'Adresse non valable.', 404 => 'Introuvable.', 500 => 'Une erreur est survenue.'],
            400     => ['Cette adresse n’est pas valable', 'Veuillez vérifier l’orthographe de l’adresse ou commencer par la page d’accueil.'],
            404     => ['Cette page n’existe pas', 'L’adresse est peut-être mal écrite, ou la page a été déplacée ou supprimée.'],
            500     => ['Une erreur est survenue', 'La page ne peut pas être affichée pour le moment. Veuillez réessayer dans quelques minutes.'],
        ],
    ];

    /** @var array<string, true> plain templates already begun: after a fatal in one, the next is taken */
    private static array $begun = [];

    private function __construct() {}

    /** The 404 page: the website's own, the plain one where there is none or it fails. */
    public static function notFound(): string
    {
        try {
            $html = self::closedArea() === null ? self::website() : null;
        } catch (\Throwable $e) {
            error_log('ErrorPage: the 404 page could not be rendered, the plain one is shown — ' . $e);
            $html = null;
        }

        return $html ?? self::plain(404);
    }

    /** The plain page for a status of {@see TEXTS}; '' when no template could be read. */
    public static function plain(int $status): string
    {
        $area  = self::closedArea();
        $texts = self::texts($area !== null ? 'de' : self::language());   // a closed area (the backend) is German
        [$title, $text] = $texts[$status] ?? $texts[500];

        $values = array_map(
            static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'),
            [
                'language'  => $texts['language'],
                'label'     => $texts['label'] . ' ' . $status,
                'title'     => $title,
                'text'      => $text,
                'linkUrl'   => $area !== null ? '/' . $area : self::homeUrl(),
                'linkLabel' => $area !== null ? $texts['area'] : $texts['home'],
            ]
        ) + ['status' => $status];

        foreach (self::plainTemplates() as $file) {
            if (isset(self::$begun[$file]) || !is_file($file)) {
                continue;
            }
            self::$begun[$file] = true;
            $level = ob_get_level();
            try {
                ob_start();
                (static function (string $z77File, array $z77Values): void {
                    extract($z77Values, EXTR_SKIP);
                    require $z77File;
                })($file, $values);
                $html = '';
                while (ob_get_level() > $level) {
                    $html = ob_get_clean() . $html;
                }
                unset(self::$begun[$file]);
                if (trim($html) !== '') {
                    return $html;
                }
            } catch (\Throwable $e) {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
                error_log('ErrorPage: ' . $file . ' could not be rendered — ' . $e);
            }
        }

        return '';
    }

    /** One short sentence for an answer that is no page: a missing image, a JSON error. */
    public static function short(int $status): string
    {
        $short = self::texts(self::language())['short'];

        return $short[$status] ?? $short[500];
    }

    /**
     * The website's 404 page, or null when the default module has none (not installed, a module of the
     * project without an `ErrorController::notFound()`).
     */
    private static function website(): ?string
    {
        $modules = DI::getModuleManager();
        $module  = $modules->getDefaultModuleKey();
        if (!in_array($module, $modules->getModuleKeys(), true)) {   // hasModule() throws for a missing default module
            return null;
        }
        $group = $modules->getDefaultGroup($module);

        /** @var ControllerHandler $handler */
        $handler = DI::getControllerHandler();
        if (!$handler->enterErrorPage($module, $group)) {
            return null;
        }
        DI::getRequest()->enterErrorPage($module, $group);
        if (!function_exists('e')) {
            Bootstrap::loadTemplateHelpers();   // the routing failed before they were loaded
        }
        // The failed page may have been resolved already: its menu mark and its metadata are not this page's.
        $navigation = DI::getNavigationService();
        $navigation->resolveCurrent($module, $group, ControllerHandler::ERROR_CONTROLLER, ControllerHandler::ERROR_METHOD);
        $navigation->resolveUiCurrent(null);

        $response = $handler->getCurrentControllerInstance()->run();

        return $response instanceof HtmlResponse ? $response->getHtml() : null;
    }

    /** The view area the address belongs to when that area is not public (the backend), else null. */
    private static function closedArea(): ?string
    {
        try {
            $modules = DI::getModuleManager();
            $request = DI::getRequest();
            $module  = $request->hasModule() ? $request->getModule() : $request->getFirstPathSegment();
            if (!in_array($module, $modules->getModuleKeys(), true)) {
                return null;
            }
            $config = $modules->getModuleConfig($module);

            return $config?->get('viewArea', false) && !$config->get('public', false) ? $module : null;
        } catch (\Throwable) {
            return null;   // no services, no config: the neutral page
        }
    }

    private static function language(): string
    {
        try {
            return DI::getRequest()->getLanguage();
        } catch (\Throwable) {
            return 'de';   // the error came before the address was read
        }
    }

    /** The home page in the language of the page; without services simply the root. */
    private static function homeUrl(): string
    {
        try {
            $language = DI::getRequest()->getLanguage();

            return $language === DI::getI18n()->getDefaultLanguage() ? '/' : '/' . $language;
        } catch (\Throwable) {
            return '/';
        }
    }

    /** @return array<int|string, mixed> the texts of $language, else the German ones; `language` says which */
    private static function texts(string $language): array
    {
        $language = isset(self::TEXTS[$language]) ? $language : 'de';

        return self::TEXTS[$language] + ['language' => $language];
    }

    /** @return list<string> the project's template, then the kernel's */
    private static function plainTemplates(): array
    {
        $files = [dirname(__DIR__, 3) . '/shared' . self::TEMPLATE];
        if (defined('ABS_BASE_PATH')) {
            array_unshift($files, ABS_BASE_PATH . '/override/z77/shared' . self::TEMPLATE);
        }

        return $files;
    }
}
