<?php
// This file is part of Moodle - http://moodle.org/
//
// WAM Akademi — kurs video listesi ve bölüm içi sıra.

namespace local_wamakademi;

defined('MOODLE_INTERNAL') || die();

/**
 * Video resource tespiti (MP4 / MOV), yönetim listesi ve Moodle move_before ile sıra.
 */
class course_videos {

    /**
     * Yükleme ve listede kabul edilen uzantılar.
     *
     * @return string[]
     */
    public static function allowed_video_extensions(): array {
        return ['mp4', 'mov'];
    }

    /**
     * Yükleme ve listede kabul edilen MIME türleri.
     *
     * @return string[]
     */
    public static function allowed_video_mimetypes(): array {
        return ['video/mp4', 'video/quicktime'];
    }

    /**
     * Filepicker accepted_types listesi.
     *
     * @return string[]
     */
    public static function filepicker_accepted_types(): array {
        return ['.mp4', '.mov', 'video/mp4', 'video/quicktime'];
    }

    /**
     * Saklanmış dosya kabul edilen video mu?
     *
     * @param \stored_file $file
     * @return bool
     */
    public static function is_allowed_video_file(\stored_file $file): bool {
        $ext = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        $mime = (string)$file->get_mimetype();
        if (!in_array($ext, self::allowed_video_extensions(), true)) {
            return false;
        }
        if (in_array($mime, self::allowed_video_mimetypes(), true)) {
            return true;
        }
        // Bazı ortamlarda .mov video/mp4 olarak etiketlenir.
        return $ext === 'mov' && str_starts_with($mime, 'video/');
    }

    /**
     * Ana dosyası kabul edilen video (MP4/MOV) olan resource mi?
     *
     * @param \cm_info|\stdClass $cm
     * @return bool
     */
    public static function is_mp4_resource($cm): bool {
        if (($cm->modname ?? '') !== 'resource' || !empty($cm->deletioninprogress)) {
            return false;
        }
        $cmid = (int)($cm->id ?? 0);
        if ($cmid <= 0) {
            return false;
        }
        $modcontext = \context_module::instance($cmid, IGNORE_MISSING);
        if (!$modcontext) {
            return false;
        }
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $modcontext->id,
            'mod_resource',
            'content',
            0,
            'sortorder DESC, id ASC',
            false
        );
        if (empty($files)) {
            return false;
        }
        $mainfile = reset($files);
        return self::is_allowed_video_file($mainfile);
    }

    /**
     * Bölüm sırasıyla kursun tüm videoları (taslak + yayında).
     *
     * @param \stdClass $course
     * @return array<int, array>
     */
    public static function list_for_management(\stdClass $course): array {
        $modinfo = get_fast_modinfo($course);
        $rows = [];
        $bysection = [];

        foreach ($modinfo->get_cms() as $cm) {
            if (!self::is_mp4_resource($cm)) {
                continue;
            }
            $sectionnum = (int)$cm->sectionnum;
            if (!isset($bysection[$sectionnum])) {
                $bysection[$sectionnum] = [];
            }
            $bysection[$sectionnum][] = $cm;
        }

        foreach ($bysection as $sectionnum => $cms) {
            $count = count($cms);
            foreach ($cms as $index => $cm) {
                $status = video_status::for_cm($cm, $course);
                $rows[] = [
                    'cmid' => (int)$cm->id,
                    'name' => format_string($cm->name),
                    'sectionnum' => $sectionnum,
                    'sectionname' => format_string(get_section_name($course, $sectionnum)),
                    'visible' => (int)$cm->visible,
                    'statuscode' => $status['code'],
                    'statuslabel' => $status['label'],
                    'isdraft' => ((int)$cm->visible === 0),
                    'ispublished' => ((int)$cm->visible === 1),
                    'position' => $index + 1,
                    'canmoveup' => ($index > 0),
                    'canmovedown' => ($index < $count - 1),
                    'previewurl' => (new \moodle_url('/local/wamakademi/upload.php', [
                        'courseid' => (int)$course->id,
                        'sectionnum' => $sectionnum,
                        'previewcmid' => (int)$cm->id,
                    ]))->out(false),
                ];
            }
        }

        return $rows;
    }

    /**
     * Öğrenciye görünür yayımlı resource'lar (devam URL'si için).
     * PDF dahil tüm görünür resource'lar; taslak seçilmez.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return \cm_info[]
     */
    public static function published_resources_for_user(\stdClass $course, int $userid): array {
        $modinfo = get_fast_modinfo($course, $userid);
        $resources = [];
        foreach ($modinfo->get_cms() as $cm) {
            if ($cm->modname !== 'resource' || !empty($cm->deletioninprogress)) {
                continue;
            }
            if ((int)$cm->visible !== 1) {
                continue;
            }
            if (!$cm->uservisible) {
                continue;
            }
            $resources[] = $cm;
        }
        return $resources;
    }

    /**
     * Bölüm içinde komşu video ile yer değiştir (Yukarı / Aşağı).
     *
     * @param \stdClass $course
     * @param int $cmid
     * @param string $direction up|down
     * @return bool
     */
    public static function move_in_section(\stdClass $course, int $cmid, string $direction): bool {
        if (!in_array($direction, ['up', 'down'], true) || $cmid <= 0) {
            return false;
        }

        $modinfo = get_fast_modinfo($course);
        if (!isset($modinfo->cms[$cmid])) {
            return false;
        }
        $cm = $modinfo->cms[$cmid];
        if (!self::is_mp4_resource($cm)) {
            return false;
        }

        $sectionvideos = [];
        foreach ($modinfo->get_cms() as $candidate) {
            if ((int)$candidate->sectionnum !== (int)$cm->sectionnum) {
                continue;
            }
            if (!self::is_mp4_resource($candidate)) {
                continue;
            }
            $sectionvideos[] = (int)$candidate->id;
        }

        $pos = array_search($cmid, $sectionvideos, true);
        if ($pos === false) {
            return false;
        }

        if ($direction === 'up') {
            if ($pos < 1) {
                return false;
            }
            $beforecmid = $sectionvideos[$pos - 1];
            return \core_courseformat\formatactions::cm($course)->move_before($cmid, $beforecmid);
        }

        // down: sonraki videoyu bunun önüne al → bu video bir alta iner.
        if ($pos >= count($sectionvideos) - 1) {
            return false;
        }
        $nextcmid = $sectionvideos[$pos + 1];
        return \core_courseformat\formatactions::cm($course)->move_before($nextcmid, $cmid);
    }

    /**
     * Ana sayfa kartı: yayımlı video sayısı, toplam dakika, ödev ve sınav sayısı.
     *
     * PowerPoint, Word ve diğer dokümanlar videoya dahil edilmez.
     *
     * @param \stdClass $course
     * @param int $userid
     * @return array{videocount:int, minutes:int, hasduration:bool, assigncount:int, quizcount:int}
     */
    public static function card_facts(\stdClass $course, int $userid): array {
        $modinfo = get_fast_modinfo($course, $userid);
        $videos = 0;
        $seconds = 0.0;
        $knownduration = false;
        $assigns = 0;
        $quizzes = 0;

        foreach ($modinfo->get_cms() as $cm) {
            if (!empty($cm->deletioninprogress) || !$cm->uservisible) {
                continue;
            }
            if ($cm->modname === 'assign') {
                $assigns++;
                continue;
            }
            if ($cm->modname === 'quiz') {
                $quizzes++;
                continue;
            }
            if ($cm->modname !== 'resource' || (int)$cm->visible !== 1 || !self::is_mp4_resource($cm)) {
                continue;
            }
            $videos++;
            $length = self::resource_duration_seconds($cm);
            if ($length > 0) {
                $seconds += $length;
                $knownduration = true;
            }
        }

        return [
            'videocount' => $videos,
            'minutes' => $knownduration ? max(1, (int)round($seconds / 60)) : 0,
            'hasduration' => $knownduration,
            'assigncount' => $assigns,
            'quizcount' => $quizzes,
        ];
    }

    /**
     * Video dosyasının süresi (saniye). İzleme kaydı, dosya okunamazsa yedektir.
     *
     * @param \cm_info|\stdClass $cm
     * @return float
     */
    public static function resource_duration_seconds($cm): float {
        global $DB;

        $cmid = (int)($cm->id ?? 0);
        if ($cmid <= 0) {
            return 0.0;
        }
        $modcontext = \context_module::instance($cmid, IGNORE_MISSING);
        if (!$modcontext) {
            return 0.0;
        }
        $fs = get_file_storage();
        $files = $fs->get_area_files(
            $modcontext->id,
            'mod_resource',
            'content',
            0,
            'sortorder DESC, id ASC',
            false
        );
        $file = $files ? reset($files) : null;
        if ($file && self::is_allowed_video_file($file)) {
            $path = $fs->get_file_system()->get_local_path_from_storedfile($file, false);
            if (is_string($path) && is_readable($path)) {
                $seconds = self::container_duration_seconds($path);
                if ($seconds > 0) {
                    return $seconds;
                }
            }
        }

        $fallback = $DB->get_field_sql(
            "SELECT MAX(duration) FROM {local_wamakademi_progress} WHERE cmid = :cmid AND duration > 0",
            ['cmid' => $cmid]
        );
        return $fallback ? (float)$fallback : 0.0;
    }

    /**
     * MP4/MOV mvhd kutusundan süre okur. Dosyanın tamamını belleğe almaz.
     *
     * @param string $path
     * @return float
     */
    public static function container_duration_seconds(string $path): float {
        $fh = @fopen($path, 'rb');
        if (!$fh) {
            return 0.0;
        }
        $size = (int)@filesize($path);
        $seconds = $size > 16 ? self::find_mvhd_duration($fh, 0, $size, 0) : 0.0;
        fclose($fh);
        return $seconds;
    }

    /**
     * @param resource $fh
     * @param int $start
     * @param int $end
     * @param int $depth
     * @return float
     */
    private static function find_mvhd_duration($fh, int $start, int $end, int $depth): float {
        $pos = $start;
        while ($pos + 8 <= $end && $depth < 8) {
            fseek($fh, $pos);
            $header = fread($fh, 8);
            if ($header === false || strlen($header) < 8) {
                break;
            }
            $boxsize = unpack('N', substr($header, 0, 4))[1];
            $type = substr($header, 4, 4);
            $head = 8;
            if ($boxsize === 1 && $pos + 16 <= $end) {
                $extended = fread($fh, 8);
                if ($extended === false || strlen($extended) < 8) {
                    break;
                }
                $hi = unpack('N', substr($extended, 0, 4))[1];
                $lo = unpack('N', substr($extended, 4, 4))[1];
                $boxsize = ($hi * 4294967296) + $lo;
                $head = 16;
            } else if ($boxsize === 0) {
                $boxsize = $end - $pos;
            }
            if ($boxsize < $head) {
                break;
            }
            $next = $pos + $boxsize;
            if ($type === 'mvhd') {
                return self::read_mvhd_duration($fh, $pos + $head);
            }
            if ($type === 'moov') {
                $found = self::find_mvhd_duration($fh, $pos + $head, min($next, $end), $depth + 1);
                if ($found > 0) {
                    return $found;
                }
            }
            if ($next <= $pos) {
                break;
            }
            $pos = $next;
        }
        return 0.0;
    }

    /**
     * @param resource $fh
     * @param int $offset
     * @return float
     */
    private static function read_mvhd_duration($fh, int $offset): float {
        fseek($fh, $offset);
        $version = fread($fh, 1);
        if ($version === false || $version === '') {
            return 0.0;
        }
        if (ord($version) === 1) {
            fseek($fh, $offset + 20);
            $scaleb = fread($fh, 4);
            $hib = fread($fh, 4);
            $lob = fread($fh, 4);
            if ($scaleb === false || $hib === false || $lob === false) {
                return 0.0;
            }
            $timescale = unpack('N', $scaleb)[1];
            $duration = (unpack('N', $hib)[1] * 4294967296) + unpack('N', $lob)[1];
        } else {
            fseek($fh, $offset + 12);
            $scaleb = fread($fh, 4);
            $durb = fread($fh, 4);
            if ($scaleb === false || $durb === false) {
                return 0.0;
            }
            $timescale = unpack('N', $scaleb)[1];
            $duration = unpack('N', $durb)[1];
        }
        if ($timescale <= 0) {
            return 0.0;
        }
        return $duration / $timescale;
    }
}
