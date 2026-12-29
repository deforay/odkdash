<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Audit\AuditScore;
use Application\Service\CommonService;
use ArrayObject;

/**
 * One v3 or v6 audit, as the reports read it: escaped values, answers, photos and
 * corrective actions.
 */
final class SpiAudit
{
    /** The file with the texts of each version's form. */
    private const array LABEL_FILES = [3 => 'label.php', 6 => 'label-spi-v6.php'];

    /** The settings page saves a locale, and older installs hold the name of the language. */
    private const array LANGUAGES = ['fr_FR' => 'French', 'pt_BR' => 'Portuguese', 'es_ES' => 'Spanish'];

    /** The name of the language in the label file. */
    public readonly string $language;

    /** @var array<string, mixed> */
    private readonly array $audit;

    /** @var array<string, string> */
    private readonly array $labels;

    /** @param array<string, mixed>|ArrayObject<string, mixed> $audit a row of spi_form_v_3 or spi_form_v_6 */
    public function __construct(array|ArrayObject $audit, string $language, public readonly int $version)
    {
        $this->language = self::LANGUAGES[$language] ?? $language;
        $this->audit = $audit instanceof ArrayObject ? $audit->getArrayCopy() : $audit;
        $labels = json_decode((string) file_get_contents(CONFIG_PATH . '/' . self::LABEL_FILES[$version]), true);
        // In v6, the other languages lack the labels of the newest questions.
        $this->labels = array_filter($labels[$this->language] ?? []) + $labels['English'];
    }

    /** The form's text for a field, such as label('TESTSITE/level'). */
    public function label(string $field, string $kind = 'label'): string
    {
        return $this->labels["/SPI_RT/$field:$kind"] ?? '';
    }

    /** A stored value, escaped. */
    public function value(string $field): string
    {
        return CommonService::escapeHtml($this->audit[$field] ?? '');
    }

    /** A stored choice, and the text typed for "other". */
    public function choice(string $field, string $separator): string
    {
        $other = $this->value($field . '_other');

        return $this->value($field) . ($other === '' ? '' : $separator . $other);
    }

    public function isYes(string $field): bool
    {
        return strtolower((string) ($this->audit[$field] ?? '')) === 'yes';
    }

    public function date(): string
    {
        return CommonService::escapeHtml(
            CommonService::humanReadableDateFormat((string) ($this->audit['assesmentofaudit'] ?? ''))
        );
    }

    /** The name of the facility the audit is linked to, or the name typed on the form. */
    public function facilityName(): string
    {
        $linked = trim((string) ($this->audit['facilityInfo']['fName'] ?? ''));

        return $linked === '' ? $this->value('facilityname') : CommonService::escapeHtml(ucwords($linked));
    }

    /** The ID of that facility, in the capitals it was typed in. */
    public function facilityId(): string
    {
        $linked = trim((string) ($this->audit['facilityInfo']['ffId'] ?? ''));

        return $linked === '' ? $this->value('facilityid') : CommonService::escapeHtml($linked);
    }

    /**
     * The value of a numbered question, escaped. In v6 the column name goes on
     * after the number: 'PERSONAL_Q_1_2' is PERSONAL_Q_1_2_HIV_TESTING_REGISTER.
     */
    public function question(string $number): string
    {
        foreach ($this->audit as $field => $value) {
            if (preg_match('/^' . $number . '(_[A-Z]|$)/', $field) === 1) {
                return CommonService::escapeHtml($value);
            }
        }

        return '';
    }

    /**
     * The result line: the percentage and the level, or $noScore for an audit
     * without a score. $levels holds the name of each level.
     *
     * @param array<int, string> $levels
     */
    public function result(string $field, string $label, array $levels, string $noScore): string
    {
        $level = AuditScore::level($this->audit[$field] ?? null);
        if ($level === null) {
            return $label . ' = ' . $noScore;
        }
        return $label . ' = ' . AuditScore::shown($this->audit[$field]) . '%&nbsp;<span style="' . self::levelStyle($level) . '">&nbsp; '
            . $levels[$level] . ' &nbsp;</span>';
    }

    /** The colours of a level, as CSS. */
    public static function levelStyle(int $level): string
    {
        return [
            'background-color: #C00000; color: #FFF;',
            'background-color: #E36C0A;',
            'background-color: #FFFF00;',
            'background-color: #92D050;',
            'background-color: #00B050;',
        ][$level];
    }

    /**
     * A photo or signature saved with the audit, or ''. Older audits name a
     * web address instead, and a report never loads one.
     */
    public function photo(string $field, string $style): string
    {
        $stored = (string) ($this->audit[$field] ?? '');
        $file = basename((string) (json_decode($stored, true)['filename'] ?? $stored));
        $folder = CommonService::privateUploadFolder('media-attachments') . '/'
            . basename(str_replace('uuid:', '', (string) ($this->audit['uuid'] ?? '')));

        return $file === '' ? '' : ReportPdf::image("$folder/$file", $style);
    }

    /** Whether the audit is from an older form, which sends its corrective actions as a list. */
    public function hasActionList(): bool
    {
        return array_is_list($this->storedActions());
    }

    /**
     * The corrective actions that hold text. A newer form sends one entry for
     * each section, and names each field after its section.
     *
     * @return list<array{immediate: bool, followup: bool, section: string, texts: list<string>}>
     */
    public function correctiveActions(): array
    {
        $stored = $this->storedActions();
        $actions = [];
        if (array_is_list($stored)) {
            foreach ($stored as $action) {
                $type = $action['correction'] ?? '';
                $fields = ['deficiency', 'auditorcomment', 'action', 'timeline'];
                $actions[] = self::action($type === 'Immediate', $type === 'Followup', $action, 'sectionno', $fields);
            }
        } else {
            foreach (['PERSONAL', 'PHYSICAL', 'SAFETY', 'PRETEST', 'TEST', 'POSTTEST', 'EQA', 'RTRI_SECTION'] as $section) {
                foreach (['IMMEDIATE', 'FOLLOWUP'] as $type) {
                    $entry = ($section === 'RTRI_SECTION' ? 'RTRI' : $section) . "_CORRECTIVE_ACTIONS_$type";
                    $fields = array_map(
                        static fn(string $name): string => "{$section}_{$name}_$type",
                        ['DEFICIENCY', 'ACTION', 'RECOMMENDATIONS', 'TIMELINE']
                    );
                    $actions[] = self::action(
                        $type === 'IMMEDIATE',
                        $type === 'FOLLOWUP',
                        $stored[$entry] ?? [],
                        "{$section}_SECTIONNO_$type",
                        $fields
                    );
                }
            }
        }

        return array_values(array_filter(
            $actions,
            static fn(array $action): bool => trim($action['section'] . implode('', $action['texts'])) !== ''
        ));
    }

    /**
     * @param array<string, mixed> $stored
     * @param list<string> $fields
     * @return array{immediate: bool, followup: bool, section: string, texts: list<string>}
     */
    private static function action(bool $immediate, bool $followup, array $stored, string $section, array $fields): array
    {
        // An audit imported as XML holds an empty list for a blank field.
        $text = static fn(string $field): string => is_scalar($stored[$field] ?? null) ? (string) $stored[$field] : '';

        return [
            'immediate' => $immediate,
            'followup' => $followup,
            'section' => $text($section),
            'texts' => array_map($text, $fields),
        ];
    }

    /** @return array<array-key, mixed> */
    private function storedActions(): array
    {
        $stored = json_decode((string) ($this->audit['correctiveaction'] ?? ''), true);

        return is_array($stored) ? $stored : [];
    }
}
