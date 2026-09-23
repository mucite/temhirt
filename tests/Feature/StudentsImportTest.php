<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Support\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class StudentsImportTest extends TestCase
{
    use RefreshDatabase;

    private function uploadCsv(string $csv, string $classId): TestResponse
    {
        $file = UploadedFile::fake()->createWithContent('roster.csv', $csv);

        return $this->post('/students/import', [
            'csv_file' => $file,
            'class_id' => $classId,
        ]);
    }

    public function test_valid_csv_imports_rows_in_one_batch(): void
    {
        $ctx = $this->actingAsPrincipal();

        $csv = "name,parent_name,parent_phone,parent_language\n"
             ."Liya,Hiwot,0911000201,am\n"
             ."Bekele,Almaz,0911000202,am\n"
             ."Sara,Tesfaye,0911000203,en\n";

        $resp = $this->uploadCsv($csv, $ctx['class']->id);
        $resp->assertRedirect();
        $resp->assertSessionHasNoErrors();

        $this->assertSame(3, Student::where('school_id', $ctx['school']->id)->count(),
            'all three rows should land in one batch insert');
        $this->assertSame('Liya', Student::where('parent_phone', '0911000201')->value('name'));
    }

    public function test_duplicate_within_csv_skipped(): void
    {
        $ctx = $this->actingAsPrincipal();

        $csv = "name,parent_name,parent_phone\n"
             ."Liya,Hiwot,0911000201\n"
             ."Liya,Hiwot,0911000201\n";   // exact dup

        $this->uploadCsv($csv, $ctx['class']->id)->assertSessionHasNoErrors();
        $this->assertSame(1, Student::count(), 'in-file dup must collapse to one row');
    }

    public function test_existing_student_in_school_skipped_as_duplicate(): void
    {
        $ctx = $this->actingAsPrincipal();
        Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Hiwot',
            'parent_phone' => '0911000201',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);

        $csv = "name,parent_name,parent_phone\n"
             ."Liya,Hiwot,0911000201\n";   // re-import same kid

        $this->uploadCsv($csv, $ctx['class']->id)->assertSessionHasNoErrors();
        $this->assertSame(1, Student::count(), 'no duplicate row created on re-import');
    }

    public function test_soft_deleted_student_reactivated_on_re_import(): void
    {
        $ctx = $this->actingAsPrincipal();
        Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Hiwot Old',
            'parent_phone' => '0911000201',
            'parent_language' => 'am',
            'is_active' => false,    // previously soft-deleted
            'created_at' => now(),
        ]);

        $csv = "name,parent_name,parent_phone\n"
             ."Liya,Hiwot New,0911000201\n";

        $this->uploadCsv($csv, $ctx['class']->id)->assertSessionHasNoErrors();
        $row = Student::first();
        $this->assertTrue((bool) $row->is_active, 'reactivation expected');
        $this->assertSame('Hiwot New', $row->parent_name, 'parent_name should pick up the new value');
        $this->assertSame(1, Student::count(), 'still one row — reactivated, not duplicated');
    }

    public function test_invalid_phone_row_skipped_others_imported(): void
    {
        $ctx = $this->actingAsPrincipal();

        $csv = "name,parent_name,parent_phone\n"
             ."Liya,Hiwot,not-a-phone\n"
             ."Bekele,Almaz,0911000202\n";

        $this->uploadCsv($csv, $ctx['class']->id)->assertSessionHasNoErrors();
        $this->assertSame(1, Student::count(), 'only the valid row is imported');
        $this->assertSame('Bekele', Student::first()->name);
    }

    public function test_unique_constraint_blocks_db_level_duplicate(): void
    {
        // Simulate the TOCTOU race: a row with the same (school, name,
        // phone) tuple gets inserted between the import's pre-fetch and
        // its INSERT. The new UNIQUE index is the safety net — it must
        // refuse the duplicate row regardless of how it gets there.
        $ctx = $this->actingAsPrincipal();
        Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Hiwot',
            'parent_phone' => '0911000201',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        // Direct insert that bypasses the import's pre-fetch is exactly
        // what the migration's UNIQUE(school_id, name, parent_phone)
        // exists to block.
        TenantContext::runWithout(fn () => Student::create([
            'id' => (string) Str::uuid(),
            'school_id' => $ctx['school']->id,
            'class_id' => $ctx['class']->id,
            'name' => 'Liya',
            'parent_name' => 'Different Hiwot',
            'parent_phone' => '0911000201',
            'parent_language' => 'am',
            'is_active' => true,
            'created_at' => now(),
        ]));
    }

    public function test_missing_required_columns_returns_with_toast(): void
    {
        $ctx = $this->actingAsPrincipal();

        // Header is missing parent_phone — required.
        $csv = "name,parent_name\nLiya,Hiwot\n";

        $resp = $this->uploadCsv($csv, $ctx['class']->id);
        $resp->assertSessionHas('toast');   // toast carries the error message
        $this->assertSame(0, Student::count(), 'no rows imported when headers are bad');
    }

    /**
     * The public guide promises Amharic and "Guardian phone"-style
     * headers work, and Excel's CSV UTF-8 export (the one that keeps
     * Fidel intact) adds a BOM in front of the first header.
     */
    public function test_amharic_headers_with_bom_import(): void
    {
        $ctx = $this->actingAsPrincipal();

        $csv = "\u{FEFF}የተማሪ ስም,የአሳዳጊ ስም,የአሳዳጊ ስልክ,ቋንቋ\n"
             ."ሊያ,ሕይወት,0911000201,እንግሊዝኛ\n"
             ."በቀለ,አልማዝ,0911000202,አማርኛ\n";

        $this->uploadCsv($csv, $ctx['class']->id)->assertSessionHasNoErrors();

        $this->assertSame(2, Student::count());
        $this->assertSame('en', Student::where('parent_phone', '0911000201')->value('parent_language'));
        $this->assertSame('am', Student::where('parent_phone', '0911000202')->value('parent_language'));
    }

    public function test_guardian_phone_header_imports(): void
    {
        $ctx = $this->actingAsPrincipal();

        $csv = "Student name,Guardian name,Guardian phone\nLiya,Hiwot,0911000201\n";

        $this->uploadCsv($csv, $ctx['class']->id)->assertSessionHasNoErrors();
        $this->assertSame('Liya', Student::where('parent_phone', '0911000201')->value('name'));
    }

    public function test_teacher_cannot_import_students(): void
    {
        // The controller short-circuits with abort(403) for non-principals.
        $ctx = $this->actingAsTeacher();

        $csv = "name,parent_name,parent_phone\nLiya,Hiwot,0911000201\n";
        $this->uploadCsv($csv, $ctx['class']->id)->assertForbidden();
        $this->assertSame(0, Student::count());
    }
}
