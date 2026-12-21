<?php
// This file is part of Moodle - https://moodle.org/.
// Licensed under the GNU GPL v3 or later.

namespace block_exaport\output;

use html_writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Render the selected CV entries in the Collection editor, reader and PDF.
 *
 * @package block_exaport
 * @copyright 2026 GTN GmbH
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class collection_cv {
    /** CV lists as returned by block_exaport_get_resume_params(). */
    private const LISTS = [
        'edu' => 'educations',
        'employ' => 'employments',
        'certif' => 'certifications',
        'public' => 'publications',
        'mbrship' => 'profmembershipments',
    ];

    /** Only these editor fields may be selected by name. */
    private const FIELDS = [
        'cover', 'interests', 'goalspersonal', 'goalsacademic', 'goalscareers',
        'skillspersonal', 'skillsacademic', 'skillscareers',
    ];

    private \stdClass $resume;

    /** Load the owner's CV once, and only for Collections containing CV blocks. */
    public function __construct(int $userid, private readonly string $access) {
        global $CFG;
        require_once(__DIR__ . '/../../lib/resumelib.php');
        $this->resume = block_exaport_get_resume_params($userid, true);
    }

    /** Localised section label for the draggable editor card. */
    public static function title(string $type): string {
        if (in_array($type, self::FIELDS, true) && !in_array($type, ['cover', 'interests'], true)) {
            return get_string('resume_' . $type, 'block_exaport');
        }
        $key = match ($type) {
            'edu' => 'education_history',
            'employ' => 'employment_history',
            'cover', 'certif', 'public', 'mbrship', 'goals', 'skills', 'interests' => $type,
            default => '',
        };
        return $key === '' ? '' : get_string('cofigureblock_cvinfo_' . $key, 'block_exaport');
    }

    /** Groups store an ordered list of IDs or field names. A single block selects one entry or field. */
    public function render(\stdClass $block): string {
        $type = $block->resume_itemtype;
        $group = $block->type === 'cv_group';
        $selected = $group ? explode(',', $block->text ?? '') : [$block->itemid];
        $entries = [];
        if (isset(self::LISTS[$type])) {
            $records = $this->resume->{self::LISTS[$type]} ?? [];
            foreach ($selected as $id) {
                if (isset($records[$id])) {
                    $entry = $records[$id];
                    $entries[] = self::entry($type, $entry) . self::attachments($block, $entry->attachments ?? []);
                }
            }
        } else {
            $fields = $group && in_array($type, ['goals', 'skills'], true) ? $selected : [$type];
            foreach ($fields as $field) {
                if (!in_array($field, self::FIELDS, true) || !str_starts_with($field, $type)) {
                    continue;
                }
                $html = $this->editor_text($field);
                $html .= self::attachments($block, $this->resume->{$field . '_attachments'} ?? []);
                if ($html !== '') {
                    $entries[] = $html;
                }
            }
        }
        return implode('<br>', $entries);
    }

    /** Rewrite CV editor images in the owner's context and clean the result before displaying it. */
    private function editor_text(string $field): string {
        $html = $this->resume->{$field} ?? '';
        if ($html === '') {
            return '';
        }
        $context = \context_user::instance($this->resume->user_id);
        $html = file_rewrite_pluginfile_urls($html, 'pluginfile.php', $context->id, 'block_exaport',
            'resume_editor_' . $field, $this->resume->id);
        $html = block_exaport_add_view_access_parameter_to_url($html, $this->access, ['src', 'href']);
        return format_text($html, FORMAT_HTML);
    }

    /** Keep the existing section classes while escaping text and filtering formatted descriptions. */
    private static function entry(string $type, \stdClass $entry): string {
        $span = static fn(string $field): string => html_writer::span(s($entry->{$field} ?? ''), $type . '_' . $field);
        $description = 'description';
        $link = '';
        switch ($type) {
            case 'edu':
                $title = $span('institution') . ': ' . $span('qualname');
                $description = 'qualdescription';
                break;
            case 'employ':
                $title = $span('jobtitle') . ': ' . $span('employer');
                $description = 'positiondescription';
                break;
            case 'public':
                $title = $span('title');
                if (!empty($entry->contribution)) {
                    $title .= ' (' . s($entry->contribution) . ')';
                }
                $description = 'contributiondetails';
                if (!empty($entry->url)) {
                    $link = '<br>' . html_writer::link($entry->url, s($entry->url),
                        ['class' => 'public_url', 'target' => '_blank', 'rel' => 'noreferrer']);
                }
                break;
            default:
                $title = $span('title');
        }
        $dates = [];
        foreach (['date', 'startdate', 'enddate'] as $field) {
            if (!empty($entry->{$field})) {
                $dates[] = $span($field);
            }
        }
        if ($dates) {
            $title .= ' (' . implode(' - ', $dates) . ')';
        }
        $details = format_text($entry->{$description} ?? '', FORMAT_HTML) . $link;
        return $title . ($details !== '' ? ' ' . html_writer::div($details, $type . '_' . $description) : '');
    }

    /** Include attachment names only when the owner enabled them for this block. */
    private static function attachments(\stdClass $block, array $files): string {
        if (empty($block->resume_withfiles) || !$files) {
            return '';
        }
        $links = '';
        foreach ($files as $file) {
            $link = html_writer::link($file['fileurl'], s($file['filename']), ['target' => '_blank']);
            $links .= html_writer::tag('li', $link);
        }
        return html_writer::tag('ul', $links, ['class' => 'resume_attachments ' . $block->resume_itemtype . '_attachments']);
    }
}
