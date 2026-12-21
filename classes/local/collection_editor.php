<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU GPL v3 or later.

namespace block_exaport\local;

use block_exaport\view_category_helper;

defined('MOODLE_INTERNAL') || die();

/**
 * Drafts and form saves for an owned Collection.
 *
 * @package block_exaport
 * @copyright 2026 GTN GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class collection_editor {
    /** All content blocks in a Collection share one Moodle file area. */
    public const MAX_CONTENT_FILES = 99;

    /** Check the description against the same portfolio quota, including files pasted from another editor. */
    public static function description_file_error(int $viewid, array $editor): ?string {
        global $USER;
        $draftid = (int)($editor['itemid'] ?? 0);
        if (!$draftid) {
            return null; // Core leaves the saved file area unchanged.
        }
        if ($draftid < 0) {
            return get_string('invalidfile', 'error');
        }
        file_merge_draft_areas($draftid, \context_user::instance($USER->id)->id, $editor['text']);
        return self::editor_file_error($viewid, 'view', $draftid);
    }

    /** Only Text blocks restrict uploads to images. Both editors share the size and quota checks. */
    private static function editor_file_error(int $viewid, string $area, int $draftid, array $textpaths = []): ?string {
        global $CFG, $DB, $USER;

        $context = \context_user::instance($USER->id);
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'user', 'draft', $draftid, 'id', false);
        if (!$files && $viewid && !$fs->is_area_empty($context->id, 'block_exaport', $area, $viewid)
                && !$fs->file_exists($context->id, 'user', 'draft', $draftid, '/', '.')) {
            // An expired draft must not clear the saved files.
            return get_string('invalidfile', 'error');
        }

        if (count($files) > self::MAX_CONTENT_FILES) {
            return get_string('maxfilesreached', 'moodle', self::MAX_CONTENT_FILES);
        }

        $bytes = 0;
        $maxbytes = get_max_upload_file_size($CFG->maxbytes, $CFG->block_exaport_max_uploadfile_size ?? 0);
        if (get_user_max_upload_file_size($context, $maxbytes) === USER_CAN_IGNORE_FILE_SIZE_LIMITS) {
            $maxbytes = 0;
        }
        foreach ($files as $file) {
            $path = $file->get_filepath() . $file->get_filename();
            $legacy = isset($textpaths[$path]) && !block_exaport_is_valid_text_block_image($file);
            // Reading an alias's size via stored_file can fetch the remote document.
            $size = $file->is_external_file() ? $DB->get_field('files', 'filesize', ['id' => $file->get_id()])
                : $file->get_filesize();
            $bytes += $size;
            $oversize = !$legacy && $maxbytes > 0 && $size > $maxbytes;
            if (!$legacy && !$oversize) {
                continue;
            }

            // Preserve unchanged files even if the upload limit was lowered.
            $original = $viewid ? $fs->get_file($context->id, 'block_exaport', $area, $viewid,
                $file->get_filepath(), $file->get_filename()) : false;
            if (!$original || block_exaport_text_block_file_key($original) !== block_exaport_text_block_file_key($file)) {
                if ($oversize) {
                    return get_string('maxbytesfile', 'error', (object)['file' => s($file->get_filename()),
                        'size' => display_size($maxbytes)]);
                }
                return get_string('itemeditorimagesonly', 'block_exaport');
            }
            if ($legacy) {
                // A Personal Information attachment cannot become a new Text block link.
                $oldpaths ??= editor_files::text_paths($DB->get_records('block_exaportviewblock',
                    ['viewid' => $viewid, 'type' => 'text'], '', 'id, type, text'));
                if (!isset($oldpaths[$path])) {
                    return get_string('itemeditorimagesonly', 'block_exaport');
                }
            }
        }
        $existing = $viewid && $bytes ? $DB->get_field_sql(
            'SELECT COALESCE(SUM(filesize), 0) FROM {files}
              WHERE contextid = ? AND component = ? AND filearea = ? AND itemid = ?',
            [$context->id, 'block_exaport', $area, $viewid]
        ) : 0;
        if (block_exaport_user_quota_exceeded($context->id, $bytes - $existing)) {
            return get_string('userquotalimit', 'error');
        }
        return null;
    }

    /** Save validated title form data, including the description files and categories, for an owned Collection. */
    public static function save_title(\stdClass $view): void {
        global $DB, $USER;

        $transaction = $DB->start_delegated_transaction();
        try {
            if (!$view->id) {
                // Moodle needs the Collection ID before moving files out of the draft.
                $view->userid = $USER->id;
                $view->creatorid = $USER->id;
                $view->id = $DB->insert_record('block_exaportview', $view);
            }
            $options = ['subdirs' => true, 'maxfiles' => self::MAX_CONTENT_FILES];
            file_postupdate_standard_editor($view, 'description', $options, \context_user::instance($USER->id),
                'block_exaport', 'view', $view->id);
            if (!empty($view->autofill) || !empty($view->autofill_add)) {
                $existing = !empty($view->autofill_add) ? $view->autofill_artefacts : '';
                $view->autofill_artefacts = fill_view_with_artefacts($view->id, $existing);
            }
            $DB->update_record('block_exaportview', $view);
            $categories = is_array($view->categoryids ?? null) ? $view->categoryids : [];
            view_category_helper::sync_view_categories($view->id, $categories);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
    }

    /** Start with this Collection's files only. New Personal Information blocks link to the CV directly. */
    public static function prepare_content_draft(?int $viewid): int {
        global $USER;
        $draftid = 0;
        file_prepare_draft_area($draftid, \context_user::instance($USER->id)->id, 'block_exaport', 'view_content',
            $viewid, ['subdirs' => true]);
        return $draftid;
    }

    /**
     * Save blocks and their shared files together. A validation error leaves the existing Collection intact.
     *
     * @param int $viewid Owned Collection.
     * @param int $draftid Current user's content draft.
     * @param string $json Blocks submitted by the editor.
     * @return string|null Localised upload error, if any.
     */
    public static function save_content(int $viewid, int $draftid, string $json): ?string {
        global $DB, $USER;
        require_once(__DIR__ . '/../../blockmediafunc.php');

        $blocks = json_decode($json);
        if ($viewid <= 0 || $draftid <= 0 || (!is_array($blocks) && !is_object($blocks))) {
            throw new \invalid_parameter_exception('Invalid Collection content draft');
        }
        $contextid = \context_user::instance($USER->id)->id;
        // Rewrite only editor HTML. Rewriting the JSON itself can corrupt escaping and unrelated fields.
        foreach ($blocks as $block) {
            if (!is_object($block) || empty($block->type) || !is_string($block->text ?? '')) {
                throw new \invalid_parameter_exception('Invalid Collection block');
            }
            if (in_array($block->type, ['text', 'personal_information'], true) && isset($block->text)) {
                $text = file_merge_draft_areas($draftid, $contextid, $block->text);
                $block->text = file_rewrite_urls_to_pluginfile($text, $draftid);
            }
        }
        $error = self::editor_file_error($viewid, 'view_content', $draftid, editor_files::text_paths((array)$blocks));
        if ($error !== null) {
            return $error;
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            // TODO: Removing an image from the text can leave it counting towards quota until Collection deletion.
            // Only reclaim files after checking all blocks sharing this draft, including hidden columns,
            // Personal Information and older media. A single editor's orphan check would delete other blocks' files.
            // Size was checked above. Reapplying it here would silently drop older files.
            file_save_draft_area_files($draftid, $contextid, 'block_exaport', 'view_content', $viewid,
                ['subdirs' => true, 'maxfiles' => self::MAX_CONTENT_FILES, 'maxbytes' => 0]);
            $DB->set_field('block_exaportview', 'timemodified', time(), ['id' => $viewid]);
            $DB->delete_records('block_exaportviewblock', ['viewid' => $viewid]);
            foreach ($blocks as $block) {
                $block->viewid = $viewid;
                if (!empty($block->block_title)) {
                    // Existing titles may already be escaped when another block is edited.
                    $block->block_title = htmlspecialchars(strip_tags($block->block_title), ENT_QUOTES, 'UTF-8', false);
                }
                if ($block->type === 'media') {
                    if (!empty($block->contentmedia)) {
                        $block->width = empty($block->width) ? 360 : (int)$block->width;
                        $block->height = empty($block->height) ? 240 : (int)$block->height;
                        $block->contentmedia = process_media_url($block->contentmedia, $block->width, $block->height);
                    }
                    if (!empty($block->create_as_note)) {
                        $block->itemid = $DB->insert_record('block_exaportitem', [
                            'name' => $block->block_title, 'type' => 'note', 'userid' => $USER->id,
                            'intro' => $block->contentmedia, 'timemodified' => time(),
                        ]);
                        $block->type = 'item';
                        $block->block_title = '';
                        $block->contentmedia = '';
                        $block->width = 0;
                        $block->height = 0;
                    }
                }
                $DB->insert_record('block_exaportviewblock', $block);
            }
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        return null;
    }
}
