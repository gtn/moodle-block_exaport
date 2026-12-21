<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU GPL v3 or later.

namespace block_exaport\local;

defined('MOODLE_INTERNAL') || die();

/**
 * File references in editor HTML shared through a Collection.
 *
 * @package block_exaport
 * @copyright 2026 GTN GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class editor_files {
    /** Parse an HTML fragment without loading any external resources. */
    public static function body(string $html): \DOMElement {
        $doc = new \DOMDocument();
        $doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return $doc->getElementsByTagName('body')->item(0);
    }

    /** Return the fragment without the document wrapper. */
    public static function html(\DOMElement $body): string {
        $html = '';
        foreach ($body->childNodes as $child) {
            $html .= $body->ownerDocument->saveHTML($child);
        }
        return $html;
    }

    /** Local pluginfile path for either Moodle URL format, including sites on a subpath or a custom port. */
    public static function pluginfile_path(\moodle_url $url): string {
        // File URLs use scalar parameters. Moodle 4.5 cannot output nested query arrays.
        if (!$url->compare(new \moodle_url('/pluginfile.php'), URL_MATCH_BASE) || array_filter($url->params(), 'is_array')) {
            return '';
        }
        return rawurldecode($url->get_slashargument()) ?: ($url->get_param('file') ?? '');
    }
}
