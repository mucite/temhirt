<?php

namespace App\Http\Controllers;

use App\Models\Announcement;
use App\Models\SmsMessage;
use App\Models\Student;
use Illuminate\Http\Request;

class SmsLogController extends Controller
{
    public const PER_PAGE = 50;
    public const ALLOWED_TYPES = ['absent','grade','announce','fee','welcome','custom','note'];

    public function show(Request $request)
    {
        $me = $request->attributes->get('me');
        $active = $request->attributes->get('activeClass');

        $statusFilter = in_array($request->query('status'), ['pending','sent','delivered','failed'], true)
            ? $request->query('status') : null;
        $typeFilter = in_array($request->query('type'), self::ALLOWED_TYPES, true)
            ? $request->query('type') : null;

        // Build the visibility/scope clauses once and apply them to both
        // the listing query and the per-status-count query. Keeping the
        // scope in one closure avoids the count and the list ever drifting.
        //
        // Visibility:
        //   - Principal → full school audit trail.
        //   - Teacher   → only SMS where related_id is a student in one
        //                 of their assigned classes, or an announcement
        //                 scoped to one of their classes / school-wide.
        // The previous phone-based scoping leaked across siblings: a
        // parent with kids in two classes would expose both kids' SMS to
        // either class's teacher. related_id resolves that.
        $allowedRelated = null;
        if (! $me->isPrincipal()) {
            $myClassIds = $me->classes()->pluck('classes.id');
            $studentIds = Student::where('school_id', $me->school_id)
                ->whereIn('class_id', $myClassIds)->pluck('id');
            $announcementIds = Announcement::where('school_id', $me->school_id)
                ->where(fn ($q) => $q->whereIn('class_id', $myClassIds)->orWhereNull('class_id'))
                ->pluck('id');
            $allowedRelated = $studentIds->concat($announcementIds);
        }

        $activeRelated = null;
        if ($active) {
            $classStudentIds = Student::where('class_id', $active->id)->pluck('id');
            $classAnnouncementIds = Announcement::where('school_id', $me->school_id)
                ->where(fn ($q) => $q->where('class_id', $active->id)->orWhereNull('class_id'))
                ->pluck('id');
            $activeRelated = $classStudentIds->concat($classAnnouncementIds);
        }

        $applyScope = function ($query) use ($me, $allowedRelated, $activeRelated) {
            $query->where('school_id', $me->school_id);
            if ($allowedRelated !== null) $query->whereIn('related_id', $allowedRelated);
            if ($activeRelated  !== null) $query->whereIn('related_id', $activeRelated);
        };

        $base = SmsMessage::query();
        $applyScope($base);
        if ($statusFilter) $base->where('status', $statusFilter);
        if ($typeFilter)   $base->where('type',   $typeFilter);

        // Status totals reflect visibility/active-class scope only — they
        // don't change as the user toggles status/type chips, which keeps
        // the tiles a stable orientation point.
        $countQ = SmsMessage::query();
        $applyScope($countQ);
        $rows = $countQ->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status')->all();
        $counts = array_merge(['pending'=>0,'sent'=>0,'delivered'=>0,'failed'=>0], array_map('intval', $rows));

        $messages = $base->with('sender:id,name,role')
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return view('sms-log', [
            'messages'     => $messages,
            'counts'       => $counts,
            'statusFilter' => $statusFilter,
            'typeFilter'   => $typeFilter,
        ]);
    }
}
