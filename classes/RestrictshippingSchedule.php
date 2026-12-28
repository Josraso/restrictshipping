<?php
/**
 * Cálculo de horarios: días, hora de corte, zonas y fechas cerradas.
 * No usa nada de PrestaShop.
 *
 * Una regla es un array con:
 *   days       => array(dia => 'HH:MM' o '')   días en los que se ofrece (1 lunes … 7 domingo); la hora es el corte
 *   zones      => array(id_zone => days)       zonas con días propios (sustituyen a los generales)
 *   dates      => texto con una fecha o periodo cerrado por línea
 *   categories => array(id_category)           vacío = cualquier carrito
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class RestrictshippingSchedule
{
    /** Días que se miran hacia delante para encontrar la próxima fecha */
    const LOOK_AHEAD = 366;

    /** Días que valen para una zona */
    public static function getDays(array $rule, $idZone)
    {
        $idZone = (int) $idZone;
        if ($idZone && isset($rule['zones'][$idZone]) && is_array($rule['zones'][$idZone])) {
            return $rule['zones'][$idZone];
        }

        return isset($rule['days']) && is_array($rule['days']) ? $rule['days'] : array();
    }

    /**
     * ¿Se ofrece el transportista en ese momento?
     *
     * @param array $closed periodos cerrados ya leídos con parseDates()
     */
    public static function isAvailable(array $rule, $idZone, DateTime $when, array $closed)
    {
        $days = self::getDays($rule, $idZone);
        $day = (int) $when->format('N');
        if (!isset($days[$day])) {
            return false;
        }
        if ($days[$day] !== '' && $when->format('H:i') >= $days[$day]) {
            return false;
        }

        return !self::isClosed($when, $closed);
    }

    /**
     * Próximo momento en el que se ofrece, o null si no hay ninguno en un año.
     *
     * @return DateTime|null
     */
    public static function getNext(array $rule, $idZone, DateTime $from, array $closed)
    {
        if (!self::getDays($rule, $idZone)) {
            return null;
        }
        $when = clone $from;
        for ($i = 0; $i <= self::LOOK_AHEAD; ++$i) {
            if (self::isAvailable($rule, $idZone, $when, $closed)) {
                return $when;
            }
            $when->modify('+1 day');
            $when->setTime(0, 0, 0);
        }

        return null;
    }

    public static function isClosed(DateTime $when, array $closed)
    {
        $full = $when->format('Y-m-d');
        $short = $when->format('m-d');
        foreach ($closed as $period) {
            list($from, $to) = $period;
            $value = strlen($from) === 5 ? $short : $full;
            // Un periodo anual puede pasar de un año a otro (24/12 - 02/01)
            $inside = $from <= $to
                ? ($value >= $from && $value <= $to)
                : ($value >= $from || $value <= $to);
            if ($inside) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lee las fechas cerradas: una por línea, 25/12 (todos los años), 24/12/2027
     * o un periodo 01/08/2027 - 15/08/2027.
     *
     * @param array $wrong líneas que no se entienden
     *
     * @return array lista de array(desde, hasta), en Y-m-d o m-d
     */
    public static function parseDates($text, array &$wrong = array())
    {
        $wrong = array();
        $periods = array();
        foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s*-\s*/', $line);
            $from = self::parseDate($parts[0]);
            $to = isset($parts[1]) ? self::parseDate($parts[1]) : $from;
            if (count($parts) > 2 || $from === null || $to === null || strlen($from) !== strlen($to)
                || (strlen($from) === 10 && $from > $to)) {
                $wrong[] = $line;
                continue;
            }
            $periods[] = array($from, $to);
        }

        return $periods;
    }

    protected static function parseDate($text)
    {
        if (!preg_match('#^(\d{1,2})/(\d{1,2})(?:/(\d{4}))?$#', trim($text), $m)) {
            return null;
        }
        // Sin año se comprueba con uno bisiesto, para admitir el 29/02
        $year = isset($m[3]) ? (int) $m[3] : 2028;
        if (!checkdate((int) $m[2], (int) $m[1], $year)) {
            return null;
        }

        return isset($m[3])
            ? sprintf('%04d-%02d-%02d', $year, $m[2], $m[1])
            : sprintf('%02d-%02d', $m[2], $m[1]);
    }

    public static function isHour($text)
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $text) && $text !== '00:00';
    }
}
