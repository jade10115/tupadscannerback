<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One flexible table that powers the whole public landing page:
 * news slides, updates, job posts, programs (OO1/OO2/OO3), the DOLE 7 flagship
 * innovations, field offices and the organizational chart.
 *
 * Type-specific fields live in the JSON "meta" column, so adding a new field later
 * does not need another migration.
 *
 * The migration also seeds starter content so the page is not empty. All of it
 * can be edited or deleted from  Admin > Landing Page Editor.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('landing_contents')) {
            Schema::create('landing_contents', function (Blueprint $table) {
                $table->id();
                $table->string('type', 20);
                $table->string('title');
                $table->string('subtitle')->nullable();
                $table->longText('body')->nullable();
                $table->longText('image_url')->nullable();   // http(s) URL or a resized data: URL
                $table->string('link_url', 1000)->nullable();
                $table->json('meta')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_published')->default(true);
                $table->date('published_at')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['type', 'is_published']);
            });
        }

        if (DB::table('landing_contents')->count() === 0) {
            $this->seed();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('landing_contents');
    }

    private function add(string $type, array $row, array $meta = []): int
    {
        static $order = [];
        $order[$type] = ($order[$type] ?? 0) + 1;

        return DB::table('landing_contents')->insertGetId([
            'type'         => $type,
            'title'        => $row['title'],
            'subtitle'     => $row['subtitle'] ?? null,
            'body'         => $row['body'] ?? null,
            'image_url'    => $row['image_url'] ?? null,
            'link_url'     => $row['link_url'] ?? null,
            'meta'         => $meta ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
            'sort_order'   => $row['sort_order'] ?? $order[$type],
            'is_published' => true,
            'published_at' => $row['published_at'] ?? null,
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);
    }

    private function seed(): void
    {
        $note = 'Requirements may vary per project and year. Please confirm with your nearest DOLE Field Office or PESO before applying.';

        // ---------------------------------------------------------------- NEWS (slideshow)
        $this->add('news', [
            'title'        => 'DOLE launches seven flagship innovations to boost jobs and livelihood',
            'subtitle'     => 'Flagship',
            'body'         => "SkillPass, Tropa Negosyo Trabaho, Sagip-Trabaho, KaHANAP, Match Fund LGU, Tulong-Aral and Trabahong-Dagat were launched on October 14, 2026 under DOLE Department Order No. 239-E.\n\nScroll to the Flagship section to see how each one works and how to avail.",
            'link_url'     => 'https://pia.gov.ph/news/president-marcos-leads-launch-of-seven-dole-flagship-innovations-to-boost-jobs-livelihood-opportunities/',
            'published_at' => '2026-10-14',
        ]);
        $this->add('news', [
            'title'        => 'Sample: TUPAD payout schedule for Eastern Visayas (edit me)',
            'subtitle'     => 'Sample news',
            'body'         => 'This is a sample story. Replace it from Admin > Landing Page Editor > News. You can attach a photo, add a link and choose the date.',
            'published_at' => '2026-12-01',
        ]);
        $this->add('news', [
            'title'        => 'Sample: Job fair announcement (edit me)',
            'subtitle'     => 'Sample news',
            'body'         => 'Replace this slide with your real news. The slideshow shows every published news item automatically.',
            'published_at' => '2026-11-20',
        ]);

        // ---------------------------------------------------------------- UPDATES
        $this->add('update', [
            'title'        => 'Sample advisory: office hours during the holiday season',
            'subtitle'     => 'Advisory',
            'body'         => 'Sample update. Edit or delete it from the Landing Page Editor > Updates tab.',
            'published_at' => '2026-12-10',
        ]);
        $this->add('update', [
            'title'        => 'DOLE 7 flagship innovations now open for coordination',
            'subtitle'     => 'New',
            'body'         => 'Interested workers, groups and MSMEs may coordinate with their nearest DOLE Field Office. See the Flagship section for details.',
            'published_at' => '2026-10-14',
        ]);
        $this->add('update', [
            'title'        => 'Sample reminder: beneficiaries may avail TUPAD once every 12 months',
            'subtitle'     => 'Reminder',
            'body'         => 'Sample update. Replace it with your own announcement.',
            'published_at' => '2026-11-15',
        ]);

        // ---------------------------------------------------------------- JOBS
        $this->add('job', [
            'title'        => 'Sample: Administrative Aide (edit me)',
            'subtitle'     => 'DOLE Regional Office No. VIII',
            'body'         => 'Sample job post. Edit it or delete it from the Landing Page Editor > Job Posts tab.',
            'published_at' => '2026-12-05',
        ], [
            'employment_type' => 'Contractual',
            'place'           => 'Tacloban City, Leyte',
            'salary'          => 'Per CSC / DBM salary schedule',
            'deadline'        => '2027-01-15',
            'qualifications'  => ['Education, training, experience and eligibility per the Qualification Standards', 'Computer literate'],
            'how_to_apply'    => "Submit your letter of intent, PDS and supporting documents to the HRMO of the Regional Office or email them to the address indicated in the posting.",
        ]);
        $this->add('job', [
            'title'        => 'Sample: PESO Job Fair partner employers (edit me)',
            'subtitle'     => 'PESO / Field Office',
            'body'         => 'Sample post for jobseekers. Replace it with real vacancies.',
            'published_at' => '2026-12-02',
        ], [
            'employment_type' => 'Various',
            'place'           => 'Eastern Visayas',
            'salary'          => 'Depends on employer',
            'deadline'        => '2027-01-31',
            'qualifications'  => ['At least 18 years old', 'Registered in PhilJobNet (recommended)'],
            'how_to_apply'    => 'Bring your resume and a valid ID to the nearest PESO or DOLE Field Office.',
        ]);

        // ---------------------------------------------------------------- PROGRAMS (OO1 / OO2 / OO3)
        $p = fn (string $oo, array $row, array $m) => $this->add('program', $row, array_merge(['outcome' => $oo, 'note' => $note], $m));

        // OO1 - Employability of workers and competitiveness of MSMEs enhanced
        $p('OO1', [
            'title' => 'Job Search Assistance / PESO Employment Facilitation',
            'subtitle' => 'Find a job near you',
            'body' => 'Public Employment Service Offices (PESOs) match jobseekers with employers through job referrals, job fairs, career guidance and registration in PhilJobNet.',
        ], [
            'who' => 'Jobseekers, fresh graduates, displaced and returning workers.',
            'how_to_avail' => ['Go to your LGU PESO or the nearest DOLE Field Office.', 'Register and accomplish the jobseeker form (or register online in PhilJobNet).', 'Receive career coaching and job referrals, or join the next job fair.'],
            'requirements' => ['Resume / bio-data', 'Valid government ID', 'Diploma or certificates (if available)'],
        ]);
        $p('OO1', [
            'title' => 'Special Program for Employment of Students (SPES)',
            'subtitle' => 'Summer and holiday work for students',
            'body' => 'Gives poor but deserving students and out-of-school youth short-term employment during summer or Christmas vacation so they can help pay for their education. The employer and the government share the wage.',
        ], [
            'who' => 'Students and out-of-school youth aged 15 to 30 from poor families.',
            'how_to_avail' => ['Register at your LGU PESO during the SPES application period.', 'Submit the requirements and SPES application form.', 'Attend the orientation and report to the assigned employer.'],
            'requirements' => ['PSA birth certificate or valid ID', 'Proof of enrollment or school ID (students)', 'Certificate of indigency or proof of family income', 'Parent / guardian consent (for minors)'],
        ]);
        $p('OO1', [
            'title' => 'Government Internship Program (GIP)',
            'subtitle' => 'Work experience in government offices',
            'body' => 'Provides short-term work experience in government agencies and LGUs to unemployed graduates and young people so they become more employable.',
        ], [
            'who' => 'Unemployed young adults (18 to 30) who finished high school, TVET or college.',
            'how_to_avail' => ['Visit your LGU PESO or the nearest DOLE Field Office.', 'Fill out the GIP application form and submit the documents.', 'Wait for the referral to a host government office.'],
            'requirements' => ['PSA birth certificate or valid ID', 'Diploma, TOR or certificate of graduation', 'Barangay certification of residency'],
        ]);
        $p('OO1', [
            'title' => 'JobStart Philippines',
            'subtitle' => 'Life skills, technical training and internship',
            'body' => 'A youth employability program that combines life-skills training, technical training and an internship to help young jobseekers land their first job.',
        ], [
            'who' => 'Out-of-school, unemployed youth aged 18 to 24.',
            'how_to_avail' => ['Register at your LGU PESO.', 'Complete the assessment and enrol in the training.', 'Do the internship and receive job-matching support.'],
            'requirements' => ['Valid ID or PSA birth certificate', 'Proof of residency'],
        ]);

        // OO2 - Protection of workers' rights and maintenance of industrial peace ensured
        $p('OO2', [
            'title' => 'Single Entry Approach (SEnA)',
            'subtitle' => 'Free and fast settlement of labor issues',
            'body' => 'A 30-day conciliation-mediation service for labor and employment concerns such as unpaid wages, illegal dismissal and benefits. It is free of charge and does not need a lawyer.',
        ], [
            'who' => 'Workers and employers with a labor-related dispute.',
            'how_to_avail' => ['Go to the SEnA desk of the nearest DOLE Field Office.', 'File a Request for Assistance (RFA).', 'Attend the conference with the SEnA Desk Officer to reach a settlement.'],
            'requirements' => ['Valid ID', 'Name and address of the employer', 'Documents that support your claim (contract, payslips, notices)'],
        ]);
        $p('OO2', [
            'title' => 'Labor Standards Compliance and Technical Assistance',
            'subtitle' => 'Fair wages and benefits for every worker',
            'body' => 'DOLE checks that establishments follow labor standards (wages, 13th month pay, holiday pay, working hours) and helps employers comply through advisories and technical assistance.',
        ], [
            'who' => 'Employers and workers of private establishments.',
            'how_to_avail' => ['Employers: ask the Field Office for technical assistance or a self-assessment visit.', 'Workers: report violations to the Field Office or the DOLE hotline.'],
            'requirements' => ['Business name and address', 'Brief description of the concern'],
        ]);
        $p('OO2', [
            'title' => 'Occupational Safety and Health (OSH)',
            'subtitle' => 'Safe and healthy workplaces',
            'body' => 'Promotes safe workplaces through OSH standards, safety officer and first-aid training, and inspections. Employers must maintain an OSH program and trained personnel.',
        ], [
            'who' => 'Employers, safety officers and workers.',
            'how_to_avail' => ['Contact the Field Office for OSH seminars or consultations.', 'Submit your OSH program and required reports for review.'],
            'requirements' => ['Company profile', 'OSH program or report to be reviewed'],
        ]);
        $p('OO2', [
            'title' => 'Workers Organization Development',
            'subtitle' => 'Registration of unions and worker associations',
            'body' => 'Helps workers organize and register unions, workers associations and cooperatives, and promotes tripartism and social dialogue between labor, management and government.',
        ], [
            'who' => 'Workers who want to form or register an organization.',
            'how_to_avail' => ['Attend the pre-registration orientation at the Field Office.', 'Hold the organizational meeting and prepare the documents.', 'File the application for registration.'],
            'requirements' => ['Application form', 'Minutes of the organizational meeting', 'List of members and officers', 'Constitution and by-laws'],
        ]);

        // OO3 - Social protection for vulnerable workers strengthened
        $p('OO3', [
            'title' => 'TUPAD (Tulong Panghanapbuhay sa Ating Disadvantaged / Displaced Workers)',
            'subtitle' => 'Emergency employment for 10 to 30 days',
            'body' => 'Provides short-term emergency employment (community work such as clearing, cleaning and repair) to displaced, underemployed and seasonal workers. Beneficiaries receive wages and micro-insurance coverage.',
        ], [
            'who' => 'Workers aged 18 and above who are displaced, underemployed or seasonal. Barangay officials and those who already availed within the past 12 months are not eligible.',
            'how_to_avail' => ['Coordinate with your barangay, LGU PESO or DOLE Field Office to be included in the list of beneficiaries.', 'Attend the profiling and orientation.', 'Report for work on the schedule given and receive your wages at the payout.'],
            'requirements' => ['Valid ID (or barangay certification)', 'Accomplished beneficiary profile form', 'Proof of residency', 'Birthdate / age verification'],
        ]);
        $p('OO3', [
            'title' => 'DOLE Integrated Livelihood Program (DILP)',
            'subtitle' => 'Start or grow a small livelihood',
            'body' => 'Gives starter kits, tools or capital assistance and entrepreneurship training to workers and groups so they can build a sustainable livelihood.',
        ], [
            'who' => 'Individuals and associations in the informal sector, disadvantaged and displaced workers.',
            'how_to_avail' => ['Submit a letter of intent and livelihood proposal to the Field Office.', 'Attend the entrepreneurship orientation and assessment.', 'Receive the approved assistance and attend monitoring visits.'],
            'requirements' => ['Letter of intent', 'Livelihood project proposal', 'Group profile and list of members (for associations)', 'Valid IDs and barangay certification'],
        ]);
        $p('OO3', [
            'title' => 'Workers with Special Concerns',
            'subtitle' => 'Child labor, PWD workers, Kasambahay and more',
            'body' => 'Programs that protect the rights and welfare of vulnerable workers: elimination of child labor, employment of persons with disabilities, domestic workers (Kasambahay) and indigenous peoples.',
        ], [
            'who' => 'Child laborers and their families, persons with disabilities, domestic workers and other vulnerable workers.',
            'how_to_avail' => ['Report a case or ask for assistance at the nearest Field Office.', 'Undergo assessment so that you can be referred to the right program or service.'],
            'requirements' => ['Valid ID (if available)', 'Short description of the situation'],
        ]);

        // ---------------------------------------------------------------- DOLE 7 FLAGSHIP INNOVATIONS
        $fl = function (string $icon, string $title, string $sub, string $body, string $who, array $how, array $req = []) {
            $this->add('flagship', ['title' => $title, 'subtitle' => $sub, 'body' => $body], [
                'icon'         => $icon,
                'who'          => $who,
                'how_to_avail' => $how,
                'requirements' => $req ?: ['Detailed requirements are set in the DOLE guidelines. Please ask the nearest DOLE Field Office.'],
                'note'         => 'Launched October 14, 2026 under DOLE Department Order No. 239-E. Detailed guidelines may be updated. Please confirm with your nearest DOLE Field Office.',
            ]);
        };

        $fl('🪪', 'SkillPass', 'Your skills, documented', 'Lets TUPAD beneficiaries record their work experience and skills so they can find jobs, livelihood or further training. Qualified beneficiaries may also get skills assessment and certification through TESDA.', 'TUPAD beneficiaries.', ['Join a TUPAD project.', 'Ask the DOLE Field Office or PESO to enrol you in SkillPass.', 'Complete your skills profile and, if qualified, the TESDA assessment.']);
        $fl('🏪', 'Tropa Negosyo Trabaho (Puhunan Ko)', 'Group capital from ₱50,000 to ₱500,000', 'Helps groups set up microenterprises with start-up capital of ₱50,000 to ₱500,000, plus business training, mentoring and market support.', 'Groups of at least five (5) beneficiaries.', ['Form a group of at least five beneficiaries.', 'Coordinate with the DOLE Field Office and prepare a simple business plan.', 'Attend the training and receive the approved capital.']);
        $fl('🛟', 'Sagip-Trabaho', 'Wage subsidy that keeps workers employed', 'Provides wage subsidies for up to 90 days to qualified micro, small and medium enterprises (MSMEs) affected by mandated wage increases so that they can keep their workers.', 'Qualified micro, small and medium enterprises (MSMEs).', ['The employer coordinates with the DOLE Field Office.', 'The Field Office checks if the MSME qualifies.', 'Approved MSMEs receive the wage subsidy for up to 90 days.']);
        $fl('🤝', 'KaHANAP', 'From TUPAD to a real job', 'Connects job-ready TUPAD beneficiaries and other qualified workers with MSMEs for up to 90 days of supervised work experience that may lead to regular employment.', 'Job-ready TUPAD beneficiaries and other qualified workers.', ['Tell the Field Office or PESO that you are job-ready.', 'Get matched with a partner MSME.', 'Complete up to 90 days of supervised workplace experience.']);
        $fl('🏘️', 'Match Fund LGU', 'National + local funds for more jobs', 'Pools national and local government funds to expand temporary employment for public services, environmental protection and government digitalization.', 'Local government units, especially 4th to 6th income class municipalities.', ['The LGU coordinates with the DOLE Field Office.', 'The LGU and DOLE agree on the project and counterpart funds.', 'Workers are hired and paid through the joint fund.']);
        $fl('📚', 'Tulong-Aral', 'Help Grades 1 to 3 learners read, write and count', 'Engages qualified education graduates and academic mentors through TUPAD to help Grades 1 to 3 learners improve their reading, writing and math skills. They are trained before working with learners.', 'Qualified education graduates and academic mentors.', ['Express your interest at the DOLE Field Office or LGU PESO.', 'Be screened and trained.', 'Be assigned to a public school or approved learning venue.']);
        $fl('🎣', 'Trabahong-Dagat', 'Work and skills for coastal communities', 'Provides employment, skills training and enterprise development, especially during closed fishing seasons, covering maritime and fishing-related services, aquaculture and fisheries production, and small business development under the blue economy.', 'Fisherfolk, coastal youth and other qualified workers.', ['Coordinate with your LGU or the DOLE Field Office, especially before the closed fishing season.', 'Be profiled as a qualified beneficiary.', 'Join the employment, training or enterprise activity.']);

        // ---------------------------------------------------------------- FIELD OFFICES (coordinates from Google Maps; please verify)
        $this->add('office', ['title' => 'DOLE Regional Office No. VIII', 'subtitle' => 'Regional Office - Eastern Visayas', 'body' => 'DOLE Compound, Trece Martires St., Downtown, Tacloban City, Leyte'],
            ['phone' => '(053) 325 6293', 'email' => '', 'hours' => 'Mon - Fri, 8:00 AM - 5:00 PM', 'lat' => 11.250906, 'lng' => 125.002043]);
        $this->add('office', ['title' => 'Leyte Field Office', 'subtitle' => 'Province of Leyte', 'body' => 'Ground Floor, Leyte ICT Park (ICoT) Building, Leyte Academic Center, Pawing, Palo, Leyte'],
            ['phone' => '', 'email' => '', 'hours' => 'Mon - Fri, 8:00 AM - 5:00 PM', 'lat' => 11.177598, 'lng' => 125.002583]);
        $this->add('office', ['title' => 'Southern Leyte Field Office', 'subtitle' => 'Province of Southern Leyte', 'body' => 'Ruperto K. Kangleon St., Maasin City, Southern Leyte'],
            ['phone' => '(053) 570 0013', 'email' => '', 'hours' => 'Mon - Fri, 8:00 AM - 5:00 PM', 'lat' => 10.131799, 'lng' => 124.855285]);
        $this->add('office', ['title' => 'Samar Field Office', 'subtitle' => 'Province of Samar', 'body' => 'Catbalogan City Proper, Catbalogan City, Samar'],
            ['phone' => '', 'email' => '', 'hours' => 'Mon - Fri, 8:00 AM - 5:00 PM', 'lat' => 11.777511, 'lng' => 124.883710]);
        $this->add('office', ['title' => 'Eastern Samar Field Office', 'subtitle' => 'Province of Eastern Samar', 'body' => 'Borongan City, Eastern Samar'],
            ['phone' => '', 'email' => '', 'hours' => 'Mon - Fri, 8:00 AM - 5:00 PM', 'lat' => 11.604386, 'lng' => 125.436602]);
        $this->add('office', ['title' => 'Northern Samar Field Office', 'subtitle' => 'Province of Northern Samar', 'body' => '2nd Floor, Yononz Building, corner G.H. Del Pilar and J.P. Laurel Sts., Catarman, Northern Samar'],
            ['phone' => '(055) 500 9722', 'email' => '', 'hours' => 'Mon - Fri, 8:00 AM - 5:00 PM', 'lat' => 12.497585, 'lng' => 124.637506]);
        $this->add('office', ['title' => 'Biliran Field Office', 'subtitle' => 'Province of Biliran', 'body' => 'Naval-Caibiran Cross Country Road, Naval, Biliran'],
            ['phone' => '', 'email' => '', 'hours' => 'Mon - Fri, 8:00 AM - 5:00 PM', 'lat' => 11.562470, 'lng' => 124.396775]);

        // ---------------------------------------------------------------- ORGANIZATIONAL CHART (TEMPORARY - replace with the real tree)
        $rd   = $this->add('staff', ['title' => 'Regional Director (Name to be updated)', 'subtitle' => 'Regional Director'], ['parent_id' => null, 'division' => 'Office of the Regional Director']);
        $ard  = $this->add('staff', ['title' => 'Assistant Regional Director (Name to be updated)', 'subtitle' => 'Assistant Regional Director'], ['parent_id' => $rd, 'division' => 'Office of the Regional Director']);
        $tssd = $this->add('staff', ['title' => 'Chief, TSSD (Name to be updated)', 'subtitle' => 'Chief, Technical Support and Services Division'], ['parent_id' => $ard, 'division' => 'TSSD']);
        $this->add('staff', ['title' => 'Chief, FAD (Name to be updated)', 'subtitle' => 'Chief, Finance and Administrative Division'], ['parent_id' => $ard, 'division' => 'FAD']);
        $fos  = $this->add('staff', ['title' => 'Field Offices', 'subtitle' => 'Provincial / Field Office Heads'], ['parent_id' => $ard, 'division' => 'Field Offices']);
        foreach (['Leyte', 'Southern Leyte', 'Samar', 'Eastern Samar', 'Northern Samar', 'Biliran'] as $fo) {
            $this->add('staff', ['title' => "Head, {$fo} Field Office (Name to be updated)", 'subtitle' => "Field Office Head - {$fo}"], ['parent_id' => $fos, 'division' => 'Field Offices']);
        }
        $this->add('staff', ['title' => 'Admin Staff (Name to be updated)', 'subtitle' => 'Admin / Encoder'], ['parent_id' => $tssd, 'division' => 'TSSD']);
    }
};
