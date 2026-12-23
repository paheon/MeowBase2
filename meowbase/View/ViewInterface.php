<?php
/**
 * ViewInterface.php - Render a template to a string
 *
 * Controllers call render(). The returned string is the response body.
 * A null return means there was no template to render.
 *
 * @author Vincent Leung <meow@paheon.com>
 * @version 1.0.0
 * @license MIT
 * @package Paheon\MeowBase2\View
 */
namespace Paheon\MeowBase2\View;

interface ViewInterface {

    const CACHE_TAG = 'meow_view';

    /**
     * Renders a template with $data and returns the body string.
     * A null return means there was no template name to render.
     *
     * @param array<string, mixed> $data Variables merged into the template.
     * @param string|null $template Template name; null uses the view's stored template.
     * @return string|null Rendered body, or null when no template was selected.
     */
    public function render(array $data = [], ?string $template = null): ?string;

}
