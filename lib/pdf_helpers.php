<?php
// This file is part of Moodle - http://moodle.org/.
// Licensed under the GNU GPL v3 or later.

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../lib.php');

/**
 * Resolve an authorised Exaport image without making an HTTP request.
 *
 * @param string $source Pluginfile URL from the rendered collection.
 * @param string $access Access string of the already authorised Collection.
 * @return stored_file|false Stored image, or false when unavailable.
 */
function block_exaport_get_pdf_image_file(string $source, string $access): stored_file|false {
    return block_exaport_get_pdf_file($source, $access, image: true);
}

/** Resolve a printable image or a generated editor link within the reader's Collection. */
function block_exaport_get_pdf_file(string $source, string $access, bool $image): stored_file|false {
    try {
        $url = new moodle_url($source);
        $path = \block_exaport\local\editor_files::pluginfile_path($url);
        $args = explode('/', ltrim($path, '/'));
        if (count($args) < 4 || !ctype_digit($args[0]) || $args[1] !== 'block_exaport') {
            return false;
        }
        [$contextid, , $filearea] = $args;
        if (!$image && !in_array($filearea, ['view_content', 'item_content_text'], true)) {
            return false;
        }
        $args = array_slice($args, 3);
        $viewargs = explode('/', $access);
        $itemareas = [
            'item_file', 'item_iconfile', 'item_content', 'item_content_file', 'item_content_text', 'item_content_linked',
        ];
        // An authored image URL must stay within the Collection. The shared file resolver
        // still checks membership, current grants and the requested file against the viewer.
        if (in_array($filearea, $itemareas, true)) {
            $prefix = ['view', ...$viewargs, 'itemid'];
            if (array_slice($args, 0, count($prefix)) !== $prefix) {
                return false;
            }
        } else if ($filearea === 'view' || $filearea === 'view_content') {
            if (array_slice($args, 0, count($viewargs)) !== $viewargs) {
                return false;
            }
            // One public Category link can cover several Collections.
            if ($viewargs[0] === 'category' && (int)$url->get_param('viewid') !== optional_param('viewid', 0, PARAM_INT)) {
                return false;
            }
        } else if ($filearea === 'personal_information_view') {
            if (array_slice($args, 0, -1) !== $viewargs) {
                return false;
            }
        } else if (!str_starts_with($filearea, 'resume_editor_') || optional_param('access', '', PARAM_TEXT) !== $access) {
            // CV editor files use the reader request's access and their exact shared section.
            return false;
        }

        $context = context::instance_by_id((int)$contextid, IGNORE_MISSING);
        if (!$context) {
            return false;
        }

        // Use the real viewer and the normal file permissions, including revocations.
        $file = block_exaport_get_authorized_file($context, $filearea, $args);
        if (!$file || $file->is_directory() || $file->is_external_file() || ($image && !$file->is_valid_image())) {
            return false;
        }
        return $file;
    } catch (moodle_exception $e) {
        // A missing or newly private file should not prevent exporting the Collection.
        return false;
    }
}
