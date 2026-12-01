<?php

namespace App\Http\Controllers;

use App\Models\StaffRecord;
use App\Services\MonthlySupervision;
use Illuminate\Http\Request;

class MonthlySupervisionController extends Controller
{
    public function store(Request $request, StaffRecord $staffRecord, MonthlySupervision $supervisions)
    {
        $validated = $request->validate(['month' => ['required', 'string', 'date_format:Y-m']]);
        $result = $supervisions->generate($staffRecord, $validated['month']);

        return response()->json([
            'message' => $result['created']
                ? 'Supervision generated. The staff member can open the questions in My supervision.'
                : 'A supervision already exists for this month. Its status and saved answers have been preserved.',
        ] + $result, $result['created'] ? 201 : 200, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
