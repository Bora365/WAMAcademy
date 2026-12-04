<?php
// This file is part of Moodle - http://moodle.org/
//
// WAM Akademi — eğitim kategorilerini departman olarak kullanır.

namespace local_wamakademi;

defined('MOODLE_INTERNAL') || die();

/**
 * Üst düzey Moodle kurs kategorilerini departman listesi olarak tutar.
 */
final class departments {

    /** @var list<array{idnumber:string,name:string}> */
    public const DEFAULTS = [
        ['idnumber' => 'wam-dept-general', 'name' => 'Genel'],
        ['idnumber' => 'wam-dept-hr', 'name' => 'İnsan Kaynakları'],
        ['idnumber' => 'wam-dept-sales', 'name' => 'Satış ve Pazarlama'],
        ['idnumber' => 'wam-dept-ops', 'name' => 'Operasyon'],
        ['idnumber' => 'wam-dept-finance', 'name' => 'Finans'],
        ['idnumber' => 'wam-dept-it', 'name' => 'Bilgi Teknolojileri'],
    ];

    /**
     * İlk kurulumda eksik departmanları yazar. Yönetim ekranı devreye girdikten sonra
     * adminin sildiği veya yeniden adlandırdığı kayıtları geri getirmez.
     *
     * @return string[]
     */
    public static function ensure(): array {
        global $DB;

        $messages = [];
        $legacy = $DB->get_record('course_categories', ['id' => 1], '*', IGNORE_MISSING);
        if ($legacy) {
            $name = trim((string)$legacy->name);
            $idnumber = trim((string)$legacy->idnumber);
            if ($idnumber === '' && in_array($name, ['Kategori 1', 'Category 1', 'Miscellaneous'], true)) {
                $legacy->name = 'Genel';
                $legacy->idnumber = 'wam-dept-general';
                $DB->update_record('course_categories', $legacy);
                $messages[] = 'Kategori 1 → Genel (departman)';
            } else if ($idnumber === '' && $name === 'Genel') {
                $legacy->idnumber = 'wam-dept-general';
                $DB->update_record('course_categories', $legacy);
            }
        }

        if (!get_config('local_wamakademi', 'departments_managed')) {
            foreach (self::DEFAULTS as $spec) {
                $existing = $DB->get_record('course_categories', ['idnumber' => $spec['idnumber']], '*', IGNORE_MISSING);
                if ($existing) {
                    continue;
                }
                $byname = $DB->get_record_sql(
                    "SELECT * FROM {course_categories}
                      WHERE " . $DB->sql_compare_text('name') . " = " . $DB->sql_compare_text(':name') . "
                        AND parent = 0
                   ORDER BY id ASC",
                    ['name' => $spec['name']],
                    IGNORE_MULTIPLE
                );
                if ($byname) {
                    if (trim((string)$byname->idnumber) === '') {
                        $byname->idnumber = $spec['idnumber'];
                        $DB->update_record('course_categories', $byname);
                        $messages[] = 'Departman bağlandı: ' . $spec['name'];
                    }
                    continue;
                }
                \core_course_category::create((object) [
                    'name' => $spec['name'],
                    'idnumber' => $spec['idnumber'],
                    'parent' => 0,
                    'description' => '',
                    'descriptionformat' => FORMAT_HTML,
                    'visible' => 1,
                ]);
                $messages[] = 'Departman eklendi: ' . $spec['name'];
            }
            set_config('departments_managed', '1', 'local_wamakademi');
        }

        if ($messages) {
            \cache_helper::purge_by_event('changesincoursecat');
        }

        return $messages;
    }

    /**
     * Üst düzey departmanlar, eğitim formundaki sıra ile.
     *
     * @return list<array{id:int,name:string,idnumber:string,courses:int,children:int,candelete:bool,deletereason:string}>
     */
    public static function list_departments(): array {
        global $DB;

        $rows = $DB->get_records('course_categories', ['parent' => 0], 'sortorder ASC, id ASC');
        $coursecounts = $DB->get_records_sql_menu(
            "SELECT category, COUNT(1) FROM {course} WHERE id <> :site GROUP BY category",
            ['site' => SITEID]
        );
        $childcounts = $DB->get_records_sql_menu(
            "SELECT parent, COUNT(1) FROM {course_categories} WHERE parent <> 0 GROUP BY parent"
        );

        $list = [];
        foreach ($rows as $row) {
            $courses = (int)($coursecounts[$row->id] ?? 0);
            $children = (int)($childcounts[$row->id] ?? 0);
            $reason = '';
            if ((int)$row->id === 1) {
                $reason = get_string('definitionsdeleteroot', 'local_wamakademi');
            } else if ($courses > 0) {
                $reason = get_string('definitionsdeletecourses', 'local_wamakademi');
            } else if ($children > 0) {
                $reason = get_string('definitionsdeletechildren', 'local_wamakademi');
            }
            $list[] = [
                'id' => (int)$row->id,
                'name' => (string)$row->name,
                'idnumber' => (string)$row->idnumber,
                'courses' => $courses,
                'children' => $children,
                'candelete' => $reason === '',
                'deletereason' => $reason,
            ];
        }
        return $list;
    }

    /**
     * @param string $name
     * @param string $idnumber boşsa addan üretilir
     */
    public static function create_department(string $name, string $idnumber): void {
        self::require_site_admin();
        [$name, $idnumber] = self::clean_fields($name, $idnumber, 0, true);
        \core_course_category::create((object) [
            'name' => $name,
            'idnumber' => $idnumber,
            'parent' => 0,
            'description' => '',
            'descriptionformat' => FORMAT_HTML,
            'visible' => 1,
        ]);
        set_config('departments_managed', '1', 'local_wamakademi');
    }

    /**
     * @param int $id
     * @param string $name
     * @param string $idnumber boşsa mevcut kod kalır
     */
    public static function update_department(int $id, string $name, string $idnumber): void {
        self::require_site_admin();
        $category = self::top_level($id);
        if (trim($idnumber) === '') {
            $idnumber = (string)$category->idnumber;
        }
        [$name, $idnumber] = self::clean_fields($name, $idnumber, $id, false);
        $category->update((object) [
            'name' => $name,
            'idnumber' => $idnumber,
        ]);
    }

    public static function delete_department(int $id): void {
        self::require_site_admin();
        $category = self::top_level($id);
        if ((int)$category->id === 1) {
            throw new \moodle_exception('definitionsdeleteroot', 'local_wamakademi');
        }
        if ($category->has_courses()) {
            throw new \moodle_exception('definitionsdeletecourses', 'local_wamakademi');
        }
        if ($category->has_children()) {
            throw new \moodle_exception('definitionsdeletechildren', 'local_wamakademi');
        }
        if (!$category->can_delete_full()) {
            throw new \moodle_exception('definitionsdeleteblocked', 'local_wamakademi');
        }
        $category->delete_full(false);
    }

    public static function move_department(int $id, bool $up): void {
        self::require_site_admin();
        $category = self::top_level($id);
        $category->change_sortorder_by_one($up);
    }

    private static function require_site_admin(): void {
        global $USER;

        if (local_wamakademi_switched_roleid() || !is_siteadmin($USER)) {
            throw new \moodle_exception('definitionsnoperm', 'local_wamakademi');
        }
    }

    private static function top_level(int $id): \core_course_category {
        $category = \core_course_category::get($id, MUST_EXIST, true);
        if ((int)$category->parent !== 0) {
            throw new \moodle_exception('definitionsnotfound', 'local_wamakademi');
        }
        return $category;
    }

    /**
     * @return array{0:string,1:string}
     */
    private static function clean_fields(string $name, string $idnumber, int $exceptid, bool $generatecode): array {
        global $DB;

        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '') {
            throw new \moodle_exception('definitionsnamerequired', 'local_wamakademi');
        }
        if (\core_text::strlen($name) > 255) {
            throw new \moodle_exception('categorytoolong', 'error');
        }

        $dup = $DB->get_record_sql(
            "SELECT id FROM {course_categories}
              WHERE parent = 0 AND id <> :id AND " . $DB->sql_equal('name', ':name', false),
            ['id' => $exceptid, 'name' => $name],
            IGNORE_MULTIPLE
        );
        if ($dup) {
            throw new \moodle_exception('definitionsnameused', 'local_wamakademi');
        }

        $idnumber = trim($idnumber);
        if ($idnumber === '') {
            if (!$generatecode) {
                throw new \moodle_exception('definitionscoderequired', 'local_wamakademi');
            }
            $idnumber = self::unique_code(self::code_from_name($name), $exceptid);
        } else {
            if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/', $idnumber)) {
                throw new \moodle_exception('definitionscodeinvalid', 'local_wamakademi');
            }
            if ($DB->record_exists_select(
                'course_categories',
                'idnumber = ? AND id <> ?',
                [$idnumber, $exceptid]
            )) {
                throw new \moodle_exception('definitionscodeused', 'local_wamakademi');
            }
        }

        return [$name, $idnumber];
    }

    private static function code_from_name(string $name): string {
        $map = [
            'ı' => 'i', 'İ' => 'i', 'I' => 'i', 'ş' => 's', 'Ş' => 's',
            'ğ' => 'g', 'Ğ' => 'g', 'ü' => 'u', 'Ü' => 'u',
            'ö' => 'o', 'Ö' => 'o', 'ç' => 'c', 'Ç' => 'c',
        ];
        $text = \core_text::strtolower(strtr($name, $map));
        $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
        $text = trim($text, '-');
        if ($text === '') {
            $text = 'departman';
        }
        return 'wam-dept-' . \core_text::substr($text, 0, 80);
    }

    private static function unique_code(string $base, int $exceptid): string {
        global $DB;

        $code = \core_text::substr($base, 0, 100);
        $n = 2;
        while ($DB->record_exists_select('course_categories', 'idnumber = ? AND id <> ?', [$code, $exceptid])) {
            $suffix = '-' . $n;
            $code = \core_text::substr($base, 0, 100 - \core_text::strlen($suffix)) . $suffix;
            $n++;
            if ($n > 99) {
                throw new \moodle_exception('definitionscodeused', 'local_wamakademi');
            }
        }
        return $code;
    }
}
