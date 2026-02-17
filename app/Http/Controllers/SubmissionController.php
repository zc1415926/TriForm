<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\Lesson;
use App\Models\Submission;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class SubmissionController extends Controller
{
    public function index(): \Inertia\Response
    {
        // 获取学生表中存在的年份
        $years = \App\Models\Student::select('year')
            ->distinct()
            ->orderBy('year', 'desc')
            ->pluck('year')
            ->map(fn ($year) => (string) $year);

        return Inertia::render('submissions/index', [
            'years' => $years,
        ]);
    }

    public function show(): \Inertia\Response
    {
        // 获取学生表中存在的年份
        $years = \App\Models\Student::select('year')
            ->distinct()
            ->orderBy('year', 'desc')
            ->pluck('year')
            ->map(fn ($year) => (string) $year);

        return Inertia::render('submissions/show', [
            'years' => $years,
        ]);
    }

    public function gallery(): \Inertia\Response
    {
        return Inertia::render('submissions/gallery');
    }

    public function getAllSubmissions(Request $request): \Illuminate\Http\JsonResponse
    {
        $query = Submission::with([
            'student:id,name,year,grade,class,avatar',
            'assignment:id,name,lesson_id',
            'assignment.lesson:id,name',
        ]);

        // 年份筛选
        if ($request->has('year') && $request->query('year') !== 'all') {
            $query->whereHas('student', function ($q) use ($request): void {
                $q->where('year', $request->query('year'));
            });
        }

        // 学生姓名搜索
        if ($request->has('search') && $request->query('search')) {
            $search = $request->query('search');
            $query->whereHas('student', function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%");
            });
        }

        // 排序
        $sortField = $request->query('sort', 'created_at');
        $sortDirection = $request->query('direction', 'desc');

        $allowedSortFields = ['created_at', 'score', 'file_name'];
        if (in_array($sortField, $allowedSortFields)) {
            // 分数排序时，将 null 放在最后
            if ($sortField === 'score') {
                $query->orderByRaw('CASE WHEN score IS NULL THEN 1 ELSE 0 END');
            }
            $query->orderBy($sortField, $sortDirection === 'asc' ? 'asc' : 'desc');
        } else {
            $query->orderBy('created_at', 'desc');
        }

        // 分页
        $perPage = $request->query('per_page', 20);
        $page = $request->query('page', 1);

        $paginated = $query->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'has_more' => $paginated->hasMorePages(),
            ],
        ]);
    }

    public function getStudentsByYear(Request $request): \Illuminate\Http\JsonResponse
    {
        $year = $request->query('year');

        // 如果没有指定年份，返回所有可用年份
        if (! $year) {
            $years = \App\Models\Student::select('year')
                ->distinct()
                ->orderBy('year', 'desc')
                ->pluck('year')
                ->map(fn ($y) => (string) $y)
                ->values()
                ->all();

            return response()->json($years);
        }

        // 返回指定年份的学生列表
        $students = \App\Models\Student::where('year', $year)
            ->orderBy('name')
            ->get(['id', 'name', 'grade', 'class']);

        return response()->json(['students' => $students]);
    }

    public function getLessonsByYear(Request $request): \Illuminate\Http\JsonResponse
    {
        $year = $request->query('year');
        $lessons = Lesson::where('year', $year)
            ->where('is_active', true)
            ->with('assignments:id,name,lesson_id')
            ->orderBy('name')
            ->get(['id', 'name', 'year', 'content']);

        return response()->json($lessons);
    }

    public function getAssignmentsByLesson(Request $request): \Illuminate\Http\JsonResponse
    {
        $lessonId = $request->query('lesson_id');
        $assignments = Assignment::where('lesson_id', $lessonId)
            ->where('is_published', true)
            ->with('uploadType:id,name,extensions,max_size')
            ->orderBy('name')
            ->get(['id', 'name', 'upload_type_id', 'is_required']);

        return response()->json($assignments);
    }

    public function getSubmissionsByAssignment(Request $request): \Illuminate\Http\JsonResponse
    {
        $assignmentId = $request->query('assignment_id');
        $submissions = Submission::where('assignment_id', $assignmentId)
            ->with(['student:id,name,year', 'assignment:id,name'])
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json($submissions);
    }

    public function store(Request $request): \Illuminate\Http\RedirectResponse
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'assignments' => 'required|array',
            'assignments.*.assignment_id' => 'required|exists:assignments,id',
            'assignments.*.file' => 'required|file|max:102400',
            'assignments.*.preview_image' => 'nullable|image|max:5120',
        ]);

        $student = \App\Models\Student::findOrFail($validated['student_id']);

        foreach ($validated['assignments'] as $assignmentData) {
            $file = $assignmentData['file'];
            $previewImage = $assignmentData['preview_image'] ?? null;
            $assignment = Assignment::with('lesson')->findOrFail($assignmentData['assignment_id']);
            $uploadType = $assignment->uploadType;

            // 验证文件类型
            $extension = strtolower($file->getClientOriginalExtension());
            if (! in_array($extension, $uploadType->extensions)) {
                return redirect()->back()->with('error', "作业「{$assignment->name}」的文件类型不支持");
            }

            // 验证文件大小
            if ($file->getSize() > $uploadType->max_size) {
                return redirect()->back()->with('error', "作业「{$assignment->name}」的文件大小超出限制");
            }

            // 构建存储路径：年份/课时ID/作业ID/
            $year = $assignment->lesson->year;
            $lessonId = $assignment->lesson->id;
            $assignmentId = $assignment->id;
            $storagePath = "submissions/{$year}/{$lessonId}/{$assignmentId}";

            // 存储文件（使用 public 磁盘以便通过 Web 访问）
            $filePath = $file->store($storagePath, 'public');
            $previewImagePath = null;

            $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

            // 如果前端已经生成了缩略图（图片或3D模型），直接使用
            if ($previewImage) {
                $previewImagePath = $previewImage->store($storagePath, 'public');
            }
            // 如果是图片类型且前端没有生成缩略图，后端自动生成
            elseif (in_array($extension, $imageExtensions)) {
                // 使用 GD 库生成缩略图
                $imageInfo = getimagesize($file->getPathname());
                if ($imageInfo) {
                    [$width, $height] = $imageInfo;

                    // 如果图片超过 400x300，按比例缩放
                    if ($width > 400 || $height > 300) {
                        $thumbnailWidth = 400;
                        $thumbnailHeight = 300;

                        // 计算缩放比例
                        $ratio = min($thumbnailWidth / $width, $thumbnailHeight / $height);
                        $newWidth = (int) ($width * $ratio);
                        $newHeight = (int) ($height * $ratio);

                        // 创建缩略图
                        $thumbnail = imagecreatetruecolor($newWidth, $newHeight);

                        // 根据图片类型创建源图片
                        $source = null;
                        switch ($imageInfo[2]) {
                            case IMAGETYPE_JPEG:
                                $source = imagecreatefromjpeg($file->getPathname());
                                break;
                            case IMAGETYPE_PNG:
                                $source = imagecreatefrompng($file->getPathname());
                                // 保持 PNG 透明度
                                imagealphablending($thumbnail, false);
                                imagesavealpha($thumbnail, true);
                                $transparent = imagecolorallocatealpha($thumbnail, 255, 255, 255, 127);
                                imagefilledrectangle($thumbnail, 0, 0, $newWidth, $newHeight, $transparent);
                                break;
                            case IMAGETYPE_GIF:
                                $source = imagecreatefromgif($file->getPathname());
                                break;
                            case IMAGETYPE_WEBP:
                                $source = imagecreatefromwebp($file->getPathname());
                                break;
                            case IMAGETYPE_BMP:
                                $source = imagecreatefrombmp($file->getPathname());
                                break;
                        }

                        if ($source) {
                            // 缩放图片
                            imagecopyresampled($thumbnail, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

                            // 保存缩略图到临时文件
                            $thumbnailPath = tempnam(sys_get_temp_dir(), 'thumbnail_');
                            imagejpeg($thumbnail, $thumbnailPath, 85);

                            // 存储缩略图
                            $thumbnailFile = new \Illuminate\Http\UploadedFile(
                                $thumbnailPath,
                                $file->getClientOriginalName(),
                                'image/jpeg',
                                null,
                                true
                            );
                            $previewImagePath = $thumbnailFile->store($storagePath, 'public');

                            // 清理
                            imagedestroy($thumbnail);
                            imagedestroy($source);
                            unlink($thumbnailPath);
                        }
                    } else {
                        // 图片小于等于 400x300，使用原图作为缩略图
                        $previewImagePath = $filePath;
                    }
                }
            }

            // 检查已提交次数
            $existingCount = Submission::where('student_id', $validated['student_id'])
                ->where('assignment_id', $assignmentData['assignment_id'])
                ->count();

            if ($existingCount >= 3) {
                return redirect()->back()->with('error', "作业「{$assignment->name}」已达到最大提交次数(3次)，请联系教师删除不需要的提交后再试");
            }

            // 创建新提交记录
            Submission::create([
                'student_id' => $validated['student_id'],
                'assignment_id' => $assignmentData['assignment_id'],
                'file_path' => $filePath,
                'file_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'preview_image_path' => $previewImagePath,
                'status' => 'pending',
            ]);
        }

        return redirect()->back()->with('success', '作品提交成功');
    }

    public function updateScore(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'submission_id' => 'required|exists:submissions,id',
            'grade' => 'required|in:G,A,B,C,O',
        ]);

        $submission = Submission::findOrFail($validated['submission_id']);

        // 等级转分数映射
        $gradeScores = [
            'G' => 12,
            'A' => 10,
            'B' => 8,
            'C' => 6,
            'O' => 0,
        ];

        $score = $gradeScores[$validated['grade']];

        $submission->update([
            'score' => $score,
        ]);

        return response()->json([
            'success' => true,
            'score' => $score,
            'grade' => $validated['grade'],
        ]);
    }

    public function cancelScore(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'submission_id' => 'required|exists:submissions,id',
        ]);

        $submission = Submission::findOrFail($validated['submission_id']);

        $submission->update([
            'score' => null,
        ]);

        return response()->json([
            'success' => true,
            'score' => null,
        ]);
    }

    /**
     * 批量评分
     */
    public function batchScore(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'submission_ids' => 'required|array|min:1',
            'submission_ids.*' => 'required|exists:submissions,id',
            'grade' => 'required|in:G,A,B,C,O',
        ]);

        // 等级转分数映射
        $gradeScores = [
            'G' => 12,
            'A' => 10,
            'B' => 8,
            'C' => 6,
            'O' => 0,
        ];

        $score = $gradeScores[$validated['grade']];

        try {
            $count = Submission::whereIn('id', $validated['submission_ids'])
                ->update(['score' => $score]);

            return response()->json([
                'success' => true,
                'message' => "成功评分 {$count} 个作品",
                'count' => $count,
                'grade' => $validated['grade'],
                'score' => $score,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => '批量评分失败：'.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * 获取学生成绩报告
     */
    public function studentReport(Request $request, string $studentId): \Illuminate\Http\JsonResponse
    {
        $student = \App\Models\Student::with([
            'submissions' => function ($query): void {
                $query->with(['assignment:id,name,lesson_id', 'assignment.lesson:id,name'])
                    ->orderBy('created_at', 'desc');
            },
        ])->findOrFail($studentId);

        $submissions = $student->submissions;
        // 按作业分组，取每个作业的最高分
        $bestScores = $submissions->whereNotNull('score')
            ->groupBy('assignment_id')
            ->map(function ($assignmentSubmissions) {
                return $assignmentSubmissions->max('score');
            });
        $totalSubmissions = $submissions->groupBy('assignment_id')->count(); // 作业数量
        $scoredCount = $bestScores->count(); // 已评分的作业数量
        $totalScore = $bestScores->sum(); // 所有作业最高分的总和
        $avgScore = $scoredCount > 0 ? round($totalScore / $scoredCount, 2) : 0;

        // 计算完成率
        $totalAssignments = \App\Models\Assignment::whereHas('lesson', function ($q) use ($student): void {
            $q->where('year', $student->year);
        })->count();
        $completionRate = $totalAssignments > 0
            ? round(($totalSubmissions / $totalAssignments) * 100, 1)
            : 0;

        // 成绩分布（基于最高分）
        $gradeDistribution = [
            'G' => $bestScores->filter(fn ($score) => $score === 12)->count(),
            'A' => $bestScores->filter(fn ($score) => $score === 10)->count(),
            'B' => $bestScores->filter(fn ($score) => $score === 8)->count(),
            'C' => $bestScores->filter(fn ($score) => $score === 6)->count(),
            'O' => $bestScores->filter(fn ($score) => $score === 0)->count(),
        ];

        return response()->json([
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'grade' => $student->grade,
                'grade_text' => $student->grade_text,
                'class' => $student->class,
                'year' => $student->year,
            ],
            'statistics' => [
                'total_submissions' => $totalSubmissions,
                'scored_submissions' => $scoredCount,
                'total_score' => $totalScore,
                'average_score' => $avgScore,
                'completion_rate' => $completionRate,
                'total_assignments' => $totalAssignments,
            ],
            'grade_distribution' => $gradeDistribution,
            'submissions' => $submissions->map(function ($submission): array {
                return [
                    'id' => $submission->id,
                    'assignment_name' => $submission->assignment?->name ?? '未知作业',
                    'lesson_name' => $submission->assignment?->lesson?->name ?? '未知课时',
                    'file_name' => $submission->file_name,
                    'score' => $submission->score,
                    'created_at' => $submission->created_at->format('Y-m-d H:i'),
                ];
            }),
        ]);
    }

    /**
     * 获取班级成绩汇总
     */
    public function classReport(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'year' => 'required|integer',
            'grade' => 'required|integer|min:1|max:6',
            'class' => 'required|integer|min:1|max:20',
        ]);

        $students = \App\Models\Student::where('year', $validated['year'])
            ->where('grade', $validated['grade'])
            ->where('class', $validated['class'])
            ->with(['submissions'])
            ->get();

        $totalStudents = $students->count();

        if ($totalStudents === 0) {
            return response()->json([
                'success' => false,
                'message' => '该班级暂无学生',
            ], 404);
        }

        // 计算每个学生的成绩（同一作业取最高分）
        $studentReports = $students->map(function ($student): array {
            $submissions = $student->submissions;
            // 按作业分组取最高分
            $bestScores = $submissions->whereNotNull('score')
                ->groupBy('assignment_id')
                ->map(function ($assignmentSubmissions) {
                    return $assignmentSubmissions->max('score');
                });
            $totalScore = $bestScores->sum();
            $scoredCount = $bestScores->count();

            return [
                'id' => $student->id,
                'name' => $student->name,
                'total_submissions' => $submissions->groupBy('assignment_id')->count(),
                'scored_submissions' => $scoredCount,
                'total_score' => $totalScore,
                'average_score' => $scoredCount > 0 ? round($totalScore / $scoredCount, 2) : 0,
            ];
        })->sortByDesc('total_score')->values();

        // 添加排名
        $studentReports = $studentReports->map(function ($report, $index): array {
            $report['rank'] = $index + 1;

            return $report;
        });

        // 班级统计
        $totalSubmissions = $students->sum(function ($student): int {
            return $student->submissions->groupBy('assignment_id')->count();
        });

        $totalScoredSubmissions = $students->sum(function ($student): int {
            return $student->submissions->whereNotNull('score')->groupBy('assignment_id')->count();
        });

        $classTotalScore = $students->sum(function ($student): int {
            return $student->submissions->whereNotNull('score')
                ->groupBy('assignment_id')
                ->sum(function ($assignmentSubmissions) {
                    return $assignmentSubmissions->max('score');
                });
        });

        $averageScore = $totalScoredSubmissions > 0
            ? round($classTotalScore / $totalScoredSubmissions, 2)
            : 0;

        return response()->json([
            'success' => true,
            'class_info' => [
                'year' => $validated['year'],
                'grade' => $validated['grade'],
                'class' => $validated['class'],
                'total_students' => $totalStudents,
            ],
            'statistics' => [
                'total_submissions' => $totalSubmissions,
                'total_scored' => $totalScoredSubmissions,
                'class_total_score' => $classTotalScore,
                'class_average_score' => $averageScore,
            ],
            'students' => $studentReports,
        ]);
    }

    /**
     * 导出学生成绩报告 PDF
     */
    public function exportStudentReportPdf(string $studentId)
    {
        $student = \App\Models\Student::with([
            'submissions' => function ($query): void {
                $query->with(['assignment:id,name,lesson_id', 'assignment.lesson:id,name'])
                    ->orderBy('created_at', 'desc');
            },
        ])->findOrFail($studentId);

        $submissions = $student->submissions;
        // 按作业分组，取每个作业的最高分
        $bestScores = $submissions->whereNotNull('score')
            ->groupBy('assignment_id')
            ->map(function ($assignmentSubmissions) {
                return $assignmentSubmissions->max('score');
            });
        $totalSubmissions = $submissions->groupBy('assignment_id')->count();
        $scoredCount = $bestScores->count();
        $totalScore = $bestScores->sum();
        $avgScore = $scoredCount > 0 ? round($totalScore / $scoredCount, 2) : 0;

        // 计算完成率
        $totalAssignments = \App\Models\Assignment::whereHas('lesson', function ($q) use ($student): void {
            $q->where('year', $student->year);
        })->count();
        $completionRate = $totalAssignments > 0
            ? round(($totalSubmissions / $totalAssignments) * 100, 1)
            : 0;

        // 成绩分布（基于最高分）
        $gradeDistribution = [
            'G' => $bestScores->filter(fn ($score) => $score === 12)->count(),
            'A' => $bestScores->filter(fn ($score) => $score === 10)->count(),
            'B' => $bestScores->filter(fn ($score) => $score === 8)->count(),
            'C' => $bestScores->filter(fn ($score) => $score === 6)->count(),
            'O' => $bestScores->filter(fn ($score) => $score === 0)->count(),
        ];

        $data = [
            'student' => $student,
            'statistics' => [
                'total_submissions' => $totalSubmissions,
                'scored_submissions' => $scoredCount,
                'total_score' => $totalScore,
                'average_score' => $avgScore,
                'completion_rate' => $completionRate,
                'total_assignments' => $totalAssignments,
            ],
            'grade_distribution' => $gradeDistribution,
            'submissions' => $submissions,
            'generated_at' => now()->format('Y-m-d H:i:s'),
        ];

        return \Spatie\LaravelPdf\Facades\Pdf::view('pdf.student-report', $data)
            ->withBrowsershot(function (\Spatie\Browsershot\Browsershot $browsershot) {
                $browsershot->setChromePath('/usr/bin/google-chrome');
            })
            ->format('a4')
            ->name("{$student->name}_成绩报告.pdf");
    }

    public function destroy(string $id): \Illuminate\Http\JsonResponse
    {
        try {
            $submission = Submission::findOrFail($id);

            // 使用事务确保数据一致性
            \DB::transaction(function () use ($submission): void {
                // 删除数据库记录
                $submission->delete();

                // 删除文件
                Storage::disk('public')->delete($submission->file_path);

                // 删除预览图（如果存在）
                if ($submission->preview_image_path) {
                    Storage::disk('public')->delete($submission->preview_image_path);
                }
            });

            return response()->json([
                'success' => true,
                'message' => '删除成功',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => '删除失败：'.$e->getMessage(),
            ], 500);
        }
    }

    public function uploadPreview(Request $request, string $id): \Illuminate\Http\JsonResponse
    {
        try {
            $validated = $request->validate([
                'preview_image' => 'required|string',
            ]);

            $submission = Submission::findOrFail($id);

            // 解码 base64 图片
            $base64Image = $validated['preview_image'];
            if (str_starts_with($base64Image, 'data:image')) {
                $base64Image = preg_replace('/^data:image\/\w+;base64,/', '', $base64Image);
            }

            $imageData = base64_decode($base64Image);
            if ($imageData === false) {
                return response()->json([
                    'success' => false,
                    'message' => '无效的图片数据',
                ], 400);
            }

            // 生成文件名
            $fileName = uniqid('vox_preview_').'.png';
            $storagePath = "submissions/{$submission->assignment->lesson->id}/{$submission->assignment->id}";
            $previewPath = $storagePath.'/'.$fileName;

            // 使用事务确保数据一致性
            \DB::transaction(function () use ($submission, $previewPath, $imageData): void {
                // 删除旧的预览图
                if ($submission->preview_image_path) {
                    Storage::disk('public')->delete($submission->preview_image_path);
                }

                // 保存新图片
                Storage::disk('public')->put($previewPath, $imageData);

                // 更新数据库
                $submission->update([
                    'preview_image_path' => $previewPath,
                ]);
            });

            return response()->json([
                'success' => true,
                'preview_image_path' => $previewPath,
                'message' => '预览图上传成功',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => '上传失败：'.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * 学生登录
     */
    public function studentLogin(Request $request): \Illuminate\Http\JsonResponse
    {
        // 如果用户已通过 Fortify 登录且是学生
        $user = auth()->user();
        if ($user && $user->isStudent()) {
            $student = \App\Models\Student::where('user_id', $user->id)->first();
            if ($student) {
                return response()->json([
                    'success' => true,
                    'student' => [
                        'id' => $student->id,
                        'name' => $student->name,
                    ],
                ]);
            }
        }

        // 旧方式：从 session 获取
        $studentId = session('student_id');
        if ($studentId) {
            $student = \App\Models\Student::find($studentId);
            if ($student) {
                return response()->json([
                    'success' => true,
                    'student' => [
                        'id' => $student->id,
                        'name' => $student->name,
                    ],
                ]);
            }
        }

        return response()->json([
            'success' => false,
            'message' => '未登录',
        ], 401);
    }

    /**
     * 学生登出
     */
    public function studentLogout(Request $request): \Illuminate\Http\JsonResponse
    {
        // 清除 session 中的学生信息（向后兼容）
        session()->forget('student_id');

        // 调用 Laravel 的退出登录（Fortify）
        auth()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'success' => true,
            'message' => '已成功退出登录',
        ]);
    }

    /**
     * 学生仪表板数据
     */
    public function studentDashboard(Request $request): \Illuminate\Http\JsonResponse
    {
        $student = null;

        // 方式1：通过 Fortify 登录的用户关联
        $user = auth()->user();
        if ($user && $user->isStudent()) {
            $student = \App\Models\Student::where('user_id', $user->id)->first();
        }

        // 方式2：通过 session（向后兼容）
        if (! $student) {
            $studentId = session('student_id');
            if ($studentId) {
                $student = \App\Models\Student::find($studentId);
            }
        }

        if (! $student) {
            return response()->json([
                'success' => false,
                'message' => '请先登录',
            ], 401);
        }

        // 重新加载学生数据，包含关联关系
        $student = \App\Models\Student::with([
            'submissions' => function ($query): void {
                $query->with(['assignment:id,name,lesson_id', 'assignment.lesson:id,name'])
                    ->orderBy('created_at', 'desc');
            },
        ])->findOrFail($student->id);

        $submissions = $student->submissions;
        // 按作业分组，取每个作业的最高分
        $bestScores = $submissions->whereNotNull('score')
            ->groupBy('assignment_id')
            ->map(function ($assignmentSubmissions) {
                return $assignmentSubmissions->max('score');
            });
        $totalSubmissions = $submissions->groupBy('assignment_id')->count();
        $scoredCount = $bestScores->count();
        $totalScore = $bestScores->sum();
        $avgScore = $scoredCount > 0 ? round($totalScore / $scoredCount, 2) : 0;

        // 计算完成率
        $totalAssignments = \App\Models\Assignment::whereHas('lesson', function ($q) use ($student): void {
            $q->where('year', $student->year);
        })->count();
        $completionRate = $totalAssignments > 0
            ? round(($totalSubmissions / $totalAssignments) * 100, 1)
            : 0;

        // 计算待提交作业数
        $pendingAssignments = $totalAssignments - $totalSubmissions;

        // 成就系统（基于最高分）
        $achievements = [
            [
                'id' => 'first_submission',
                'name' => '初次尝试',
                'description' => '提交第一个作品',
                'icon' => '🌟',
                'unlocked_at' => $totalSubmissions >= 1 ? now()->toISOString() : null,
            ],
            [
                'id' => 'five_submissions',
                'name' => '创作达人',
                'description' => '提交5个作品',
                'icon' => '🎨',
                'unlocked_at' => $totalSubmissions >= 5 ? now()->toISOString() : null,
            ],
            [
                'id' => 'perfect_score',
                'name' => '完美作品',
                'description' => '获得G等级评价',
                'icon' => '👑',
                'unlocked_at' => $bestScores->filter(fn ($score) => $score === 12)->count() > 0 ? now()->toISOString() : null,
            ],
            [
                'id' => 'all_completed',
                'name' => '全勤奖',
                'description' => '完成所有作业',
                'icon' => '🏆',
                'unlocked_at' => $completionRate >= 100 ? now()->toISOString() : null,
            ],
        ];

        return response()->json([
            'success' => true,
            'student' => [
                'id' => $student->id,
                'name' => $student->name,
                'grade' => $student->grade,
                'class' => $student->class,
                'year' => $student->year,
                'avatar' => $student->avatar,
            ],
            'statistics' => [
                'total_submissions' => $totalSubmissions,
                'scored_submissions' => $scoredCount,
                'total_score' => $totalScore,
                'average_score' => $avgScore,
                'completion_rate' => $completionRate,
            ],
            'submissions' => $submissions->map(function ($submission): array {
                return [
                    'id' => $submission->id,
                    'assignment_name' => $submission->assignment?->name ?? '未知作业',
                    'lesson_name' => $submission->assignment?->lesson?->name ?? '未知课时',
                    'file_name' => $submission->file_name,
                    'score' => $submission->score,
                    'created_at' => $submission->created_at->format('Y-m-d'),
                    'preview_image_path' => $submission->preview_image_path,
                ];
            }),
            'pending_assignments' => max(0, $pendingAssignments),
            'achievements' => $achievements,
        ]);
    }

    /**
     * 点赞作品
     */
    public function likeSubmission(string $id): \Illuminate\Http\JsonResponse
    {
        $submission = Submission::findOrFail($id);

        // 这里可以添加点赞记录逻辑（如果需要记录谁点赞了）
        // 暂时只增加点赞数
        $submission->increment('likes_count');

        return response()->json([
            'success' => true,
            'likes_count' => $submission->likes_count,
        ]);
    }

    /**
     * 获取学生某作业的提交次数
     */
    public function getSubmissionCount(Request $request): \Illuminate\Http\JsonResponse
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'assignment_id' => 'required|exists:assignments,id',
        ]);

        $count = Submission::where('student_id', $validated['student_id'])
            ->where('assignment_id', $validated['assignment_id'])
            ->count();

        return response()->json([
            'count' => $count,
            'max_allowed' => 3,
            'can_submit' => $count < 3,
        ]);
    }
}
