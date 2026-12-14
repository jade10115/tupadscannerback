<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replaces the temporary org chart and field-office rows with the official
 * DOLE Regional Office VIII directory (key officials, offices, org structure).
 *
 * WARNING: this deletes ALL existing "staff" and "office" landing rows first.
 * Run it once. Photos / edits you make afterwards in the Landing Page Editor are kept.
 */
return new class extends Migration
{
    private int $order = 0;

    public function up(): void
    {
        if (!Schema::hasTable('landing_contents')) {
            return;
        }

        DB::table('landing_contents')->whereIn('type', ['staff', 'office'])->delete();

        $this->offices();
        $this->orgChart();
    }

    public function down(): void
    {
        // data load only; nothing to roll back
    }

    private function add(string $type, string $title, ?string $subtitle, ?string $body, array $meta = []): int
    {
        return DB::table('landing_contents')->insertGetId([
            'type'         => $type,
            'title'        => $title,
            'subtitle'     => $subtitle,
            'body'         => $body,
            'meta'         => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
            'sort_order'   => ++$this->order,
            'is_published' => true,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    private function offices(): void
    {
        $hours = 'Mon - Fri, 8:00 AM - 5:00 PM';

        $this->add('office', 'DOLE Regional Office No. VIII', 'Regional Office - Eastern Visayas', 'Trece Martires Street, Tacloban City', [
            'phone' => '(053) 832 0697', 'email' => 'ro8@dole.gov.ph', 'hours' => $hours,
            'head' => 'Imelda E. Romanillos, CESO IV', 'head_position' => 'Regional Director',
            'lat' => 11.250906, 'lng' => 125.002043,
            'facebook_url' => 'https://www.facebook.com/doletacloban08',
        ]);
        $this->add('office', 'North Leyte Field Office (NLFO)', 'Northern Leyte', 'Leyte Academic Center, Pawing, Palo, Leyte', [
            'phone' => '(053) 830-7186', 'email' => 'ro8_northleyte@dole.gov.ph', 'hours' => $hours,
            'head' => 'Shirley Ann B. Nebrija', 'head_position' => 'Senior LEO - NLFO Caretaker',
            'lat' => 11.177598, 'lng' => 125.002583,
        ]);
        $this->add('office', 'West Leyte Field Office (WLFO)', 'West Leyte (Ormoc City)', 'Batitinan Street, Sitio Kalipay, Brgy. Cogon, Ormoc City', [
            'phone' => '', 'mobile' => 'Smart 0999 819 9745 / Globe 0945 853 7448', 'email' => 'ro8_westleyte@dole.gov.ph', 'hours' => $hours,
            'head' => 'Rosilito T. Ygaña', 'head_position' => 'Officer-In-Charge, Senior Labor and Employment Officer',
            'lat' => 11.015770, 'lng' => 124.603160,
        ]);
        $this->add('office', 'Southern Leyte Field Office (SLFO)', 'Southern Leyte', '3rd Floor Alvarez Bldg., Brgy. Mambajao, Maasin City, Southern Leyte', [
            'phone' => '(053) 570-0013', 'email' => 'ro8_southernleyte@dole.gov.ph', 'hours' => $hours,
            'head' => 'Eden Ligaya Y. Golong', 'head_position' => 'Officer-In-Charge, Supervising Labor and Employment Officer',
        ]);
        $this->add('office', 'Biliran Field Office (BFO)', 'Biliran', '2nd Floor, Yulifem Bldg., Vicentillo Street, Naval, Biliran', [
            'phone' => '(053) 500-9765', 'mobile' => 'Smart 0963 141 4178', 'email' => 'ro8_biliran@dole.gov.ph', 'hours' => $hours,
            'head' => 'Francisco A. Segovia, Jr.', 'head_position' => 'Officer-In-Charge, Senior Labor and Employment Officer',
        ]);
        $this->add('office', 'Samar Field Office (SFO)', 'Samar', 'San Bartolome Street, Segunda Ubanon, Catbalogan City, Samar', [
            'phone' => '(055) 832-5778', 'email' => 'ro8_samar@dole.gov.ph', 'hours' => $hours,
            'head' => 'Engr. Aleksi Ceasar D. Abellar', 'head_position' => 'Chief Labor and Employment Officer',
        ]);
        $this->add('office', 'Eastern Samar Field Office (ESFO)', 'Eastern Samar', 'Brgy. Alang-alang, Borongan City, Eastern Samar', [
            'phone' => '(055) 560 1286', 'email' => 'ro8_easternsamar@dole.gov.ph', 'hours' => $hours,
            'head' => 'Salvacion A. Yepez', 'head_position' => 'Officer-In-Charge, Senior Labor and Employment Officer',
        ]);
        $this->add('office', 'Northern Samar Field Office (NSFO)', 'Northern Samar', 'Balite Street, Brgy. Calachuchi, Catarman, Northern Samar', [
            'phone' => '(055) 500 9722', 'email' => 'ro8_northernsamar@dole.gov.ph', 'hours' => $hours,
            'head' => 'Engr. Primo N. Guarin', 'head_position' => 'Officer-In-Charge, Supervising Labor and Employment Officer',
        ]);
    }

    private function orgChart(): void
    {
        $this->order = 0;

        // $p = person, $u = unit (banner box)
        $p = fn (string $name, string $pos, ?int $parent, array $m = []) =>
            $this->add('staff', $name, $pos, null, array_merge(['parent_id' => $parent], $m));
        $u = fn (string $name, ?string $tag, ?int $parent) =>
            $this->add('staff', $name, $tag, null, ['parent_id' => $parent, 'kind' => 'unit']);

        $official = fn (string $group, string $phone, string $email, string $unit) =>
            ['key_official' => 'yes', 'group' => $group, 'phone' => $phone, 'email' => $email, 'unit' => $unit];

        // ---- Regional Director and top units
        $rd = $p('Imelda E. Romanillos, CESO IV', 'Regional Director', null,
            $official('regional', '(053) 520 5742', 'ro8@dole.gov.ph', 'Office of the Regional Director'));

        $malsu = $u('Med-Arb & Legal Services Unit', 'MALSU', $rd);
        $mediator = $p('Atty. Cecilio I. Baleña', 'Mediator-Arbiter', $malsu,
            $official('regional', '(053) 520 5743', 'dolero8_malsu@gmail.com', 'Mediation and Arbitration and Legal Services Unit'));
        $p('Marlo I. Sible', 'Senior LEO', $mediator);
        $p('Ma. Lourdes V. Taldo', 'LEO III', $mediator);

        $ord = $u('Office of the Regional Director', 'ORD', $rd);
        $p('Norma Rae S. Costimiano', 'AOV - Labor Information Officer', $ord);
        $p('Allenia Niña F. Chua', 'Planning Officer III', $ord);
        $p('Antonieto J. Asis', 'Admin Aide IV', $ord);
        $p('Decelyn Mae C. Boyano', 'Admin Aide IV', $ord);

        $ard = $p('Engr. Martin T. Jequinto', 'OIC - Assistant Regional Director', $rd,
            $official('regional', '(053) 520 5749', 'ro8@dole.gov.ph', 'Office of the Assistant Regional Director'));

        // ---- Internal Management Services Division
        $imsd = $u('Internal Management Services Division', 'IMSD', $ard);
        $imsdHead = $p('Elwin A. Cervantes', 'AOV / OIC, IMSD Head (Accountant Designate)', $imsd,
            $official('regional', '(053) 520 5743', 'ro8_imsd@dole.gov.ph', 'Internal Management Services Division'));
        $p('Alejo M. Labrador Jr.', 'AOV - Records Officer', $imsdHead);
        $p('Glenda A. Ravelo', 'Senior LEO / Budget Officer', $imsdHead);
        $p('Jean C. Say', 'AOV - HRMO', $imsdHead);
        $p('Catherine T. Ambait', 'AOV / Supply Officer', $imsdHead);
        $p('Wayne Luisito C. Velasco', 'LEO III / Cashier Designate', $imsdHead);
        $p('Loubeth D. Chavero', 'Admin Assistant III', $imsdHead);
        $p('John Robinson D. So', 'Admin Aide VI', $imsdHead);

        // ---- Technical Support Services Division
        $tssd = $u('Technical Support Services Division', 'TSSD', $ard);
        $tssdHead = $p('Virgilio A. Doroja, Jr.', 'Chief Labor and Employment Officer / TSSD Chief', $tssd,
            $official('regional', '(053) 520 5749', 'ro8_tssd@dole.gov.ph', 'Technical Support Services Division'));
        foreach ([
            ['Gemma D. Dela Cruz', 'Senior LEO'], ['Neil D. Moraleta', 'Senior LEO'], ['Engr. Joseph Niño A. Pey', 'Senior LEO'],
            ['Engr. Bryan E. Saño', 'Senior LEO'], ['Katherine P. Singzon', 'Senior LEO'], ['Caselynanne C. Alota', 'Senior LEO'],
            ['Karmela G. Dela Sierra', 'LEO III'], ['Kirstine Ranz C. Orara', 'LEO III'], ['Ma. Dahlia A. Gabriana', 'LEO III'],
            ['Peter Philip V. Pates', 'ISA II'], ['Deanne Marie R. Daza', 'Statistician II'], ['Evangeline C. Bencion', 'LEO I'],
            ['Raphael Y. Cotoner', 'Admin Assistant I'],
        ] as [$n, $pos]) {
            $p($n, $pos, $tssdHead);
        }

        // ---- Field offices
        $fo = $u('Field Offices', null, $ard);

        $field = function (string $unit, string $head, string $pos, string $phone, string $email, array $staff) use ($p, $u, $fo, $official) {
            $unitId = $u($unit, null, $fo);
            $headId = $p($head, $pos, $unitId, $official('field', $phone, $email, $unit));
            foreach ($staff as [$n, $sp]) {
                $p($n, $sp, $headId);
            }
        };

        $field('Northern Leyte Field Office', 'Shirley Ann B. Nebrija', 'Senior LEO - NLFO Caretaker', '(053) 830-7186', 'ro8_northleyte@dole.gov.ph', [
            ['Ma. Alita P. Chavez', 'Senior LEO'], ['Marites H. Dy', 'Senior LEO'], ['Engr. Mark Louie D. Daza', 'Senior LEO'],
            ['Imelda M. Codilan', 'Senior LEO'], ['Malou B. Advincula', 'LEO III'], ['Sheena Marie A. Sabusap', 'LEO III'], ['Kim F. Sicoy', 'LEO III'],
        ]);
        $field('Southern Leyte Field Office', 'Eden Ligaya Y. Golong', 'Supervising LEO / Head - SLFO', '(053) 570-0013', 'ro8_southernleyte@dole.gov.ph', [
            ['Florence D. Panao', 'Senior LEO'], ['Kenneth T. Ponce', 'LEO II'], ['Feb Vrenelli A. Castil', 'LEO II'], ['Joshua L. Colibao', 'LEO II'],
        ]);
        $field('West Leyte Field Office', 'Rosilito T. Ygaña', 'Senior LEO / Head - WLFO', '', 'ro8_westleyte@dole.gov.ph', [
            ['Darwinda C. Labastida', 'Senior LEO'], ['Engr. Erwin C. Barbarona', 'LEO III'], ['Leah A. Bidua', 'LEO III'],
            ['Bergely R. Lanzarotte', 'LEO III'], ['Gayle P. Duroy', 'LEO II'], ['Marriane C. Bornasal', 'LEO III'],
        ]);
        $field('Biliran Field Office', 'Francisco A. Segovia, Jr.', 'Senior LEO / Head - BFO', '(053) 500-9765', 'ro8_biliran@dole.gov.ph', [
            ['Flordelis O. Ceniza', 'Senior LEO'], ['Arnold Dean D. Bantaculo', 'LEO II'], ['April Jade P. Mission', 'Admin Assistant II'],
        ]);
        $field('Samar Field Office', 'Engr. Aleksi Ceasar D. Abellar', 'Chief LEO / Head - SFO', '(055) 832-5778', 'ro8_samar@dole.gov.ph', [
            ['Atty. Jerold C. Amago', 'Senior LEO'], ['Karen Joan L. Libres', 'LEO III'], ['Ma. Chulla B. Corpuz', 'LEO III'], ['Raul Angelo P. Tabao', 'LEO III'],
        ]);
        $field('Eastern Samar Field Office', 'Salvacion A. Yepez', 'Senior LEO / Head - ESFO', '(055) 560 1286', 'ro8_easternsamar@dole.gov.ph', [
            ['Judith F. Aboy', 'Senior LEO'], ['Eliza Mae B. Maraya', 'LEO III'], ['Mary Jane B. Abenoja', 'LEO III'], ['Jowie M. Colibao', 'LEO III'],
        ]);
        $field('Northern Samar Field Office', 'Engr. Primo N. Guarin', 'Supervising LEO / Head - NSFO', '(055) 500 9722', 'ro8_northernsamar@dole.gov.ph', [
            ['Demmie Jose E. Uyvico', 'Senior LEO'], ['Lizlie Ann P. Ladrera', 'LEO III'], ['Nelson N. Delacruz', 'LEO III'], ['Monica A. Uyvico', 'LEO III'],
        ]);
    }
};
