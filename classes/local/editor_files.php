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

    /**
     * Find local files in the same cleaned HTML we display. A draft can contain
     * files removed from the text and older Personal Information attachments.
     *
     * @param string $html Stored editor text.
     * @param string $filearea Collection description or Collection/Page block content.
     * @return array The body and its file references grouped by file path.
     */
    private static function references(string $html, string $filearea): array {
        $body = self::body(clean_text($html, FORMAT_HTML));
        $files = [];
        $attributes = ['img' => 'src'];
        if ($filearea !== 'view') {
            // Older text blocks also support file links and embedded media.
            $attributes += ['a' => 'href', 'audio' => 'src', 'video' => 'src', 'source' => 'src', 'track' => 'src'];
        }
        foreach ($attributes as $tag => $attribute) {
            foreach ($body->getElementsByTagName($tag) as $element) {
                $src = $element->getAttribute($attribute);
                if (str_starts_with($src, '@@PLUGINFILE@@/')) {
                    $path = substr(parse_url($src, PHP_URL_PATH), strlen('@@PLUGINFILE@@'));
                    $files[rawurldecode($path)][] = [$element, $attribute];
                }
            }
        }
        return [$body, $files];
    }

    /**
     * Collect Text block references separately from Personal Information in the same file area.
     *
     * @param array $blocks Collection blocks with stored editor URLs.
     * @return array File paths keyed by their decoded name, including the leading slash.
     */
    public static function text_paths(array $blocks): array {
        $paths = [];
        foreach ($blocks as $block) {
            if (($block->type ?? '') === 'text' && str_contains($block->text ?? '', '@@PLUGINFILE@@/')) {
                [, $files] = self::references($block->text, 'view_content');
                $paths += array_fill_keys(array_keys($files), true);
            }
        }
        return $paths;
    }

    /** Require a real reference in the displayed HTML. An image tag cannot grant access to another file type. */
    public static function references_file(string $html, \stored_file $file): bool {
        if (!str_contains($html, '@@PLUGINFILE@@/')) {
            return false;
        }
        [, $files] = self::references($html, $file->get_filearea());
        $path = $file->get_filepath() . $file->get_filename();
        foreach ($files[$path] ?? [] as [$element]) {
            if ($element->tagName !== 'img' || $file->is_valid_image()) {
                return true;
            }
        }
        return false;
    }

    /** Rewrite only local file references. Never append a sharing grant to an external URL or arbitrary attribute. */
    public static function rewrite(string $html, \context_user $context, string $filearea,
            string $access, int $viewid = 0, ?collection_pdf $pdf = null): string {
        [$body, $files] = self::references($html, $filearea);
        foreach ($files as $path => $elements) {
            foreach ($elements as [$element, $attribute]) {
                $url = \moodle_url::make_pluginfile_url($context->id, 'block_exaport', $filearea, null,
                    '/' . $access . '/', substr($path, 1));
                if ($viewid) {
                    $url->param('viewid', $viewid);
                }
                if ($attribute === 'href') {
                    // Preserve download links and document anchors without copying access parameters.
                    $source = $element->getAttribute($attribute);
                    $url->set_anchor(parse_url($source, PHP_URL_FRAGMENT));
                    parse_str(parse_url($source, PHP_URL_QUERY) ?? '', $params);
                    if (($params['forcedownload'] ?? '') === '1') {
                        $url->param('forcedownload', 1);
                    }
                    $pdf?->register_editor_link($url->out(false));
                }
                $element->setAttribute($attribute, $url->out(false));
            }
        }
        return self::html($body);
    }
}
