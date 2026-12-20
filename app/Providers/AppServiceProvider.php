<?php

namespace App\Providers;

use App\Models\Employee;
use App\Models\Student;
use App\Models\StudentAcademicHistory;
use App\Models\Teacher;
use App\Services\Library\LibraryMemberService;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Route::bind('student', function (string $value): Student {
            return Student::where('student_id', $value)->first()
                ?? Student::where('id', $value)->firstOrFail();
        });

        // Module 11 (Library Management): auto library member + card on
        // Student / Teacher / Employee enrollment/joining and class-section sync.
        Student::saved(function (Student $student) {
            try {
                app(LibraryMemberService::class)->syncStudent($student);
            } catch (\Throwable $e) {
                report($e);
            }
        });
        Teacher::saved(function (Teacher $teacher) {
            try {
                app(LibraryMemberService::class)->syncTeacher($teacher);
            } catch (\Throwable $e) {
                report($e);
            }
        });
        Employee::saved(function (Employee $employee) {
            try {
                app(LibraryMemberService::class)->syncEmployee($employee);
            } catch (\Throwable $e) {
                report($e);
            }
        });
        StudentAcademicHistory::saved(function (StudentAcademicHistory $history) {
            try {
                app(LibraryMemberService::class)->syncAcademicHistory($history);
            } catch (\Throwable $e) {
                report($e);
            }
        });

        if (class_exists(Scramble::class)) {
            Scramble::afterOpenApiGenerated(function ($openApi) {
                $openApi->secure(
                    SecurityScheme::http('bearer')
                );
            });
        }
    }
}
