<?php

namespace App\Http\Controllers\Api;

use Carbon\Carbon;
use App\Models\Holiday;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use App\Models\HolidaySession;
use Illuminate\Support\Facades\Log;
use App\Http\Controllers\Controller;

class HolidayController extends Controller
{
    public function index(Request $request)
    {
        $year = date("Y");

        $holidays = Holiday::where(function ($query) use ($request) {
            $user = $request->user();
            if ($user->role_id == 5 || $user->role_id == 4) {
                $query->where('status', true);
            }
        })
            ->oldest('start_date')->get();

        $session_data = HolidaySession::orderBy('value', 'DESC')->get();

        $month_arr = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

        $month_arr_from = ['April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $month_arr_to = ['January', 'February', 'March'];
        $year_arr_from = [];
        $year_arr_to = [];
        $session_list = [];

        $last_date_arr = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];

        $holiday_arr = [];
        $global_holiday_index = [];
        $holidays_dates_index = 0;
        foreach ($session_data as $each_session) {

            $holiday_sesssion_id = $each_session->_id ?? '';
            $holiday_sesssion_name = $each_session->session_name ?? '';
            $value =  (int)$each_session->value ?? 0;

            $fromYear = $value - 1;
            $toYear = $value;

            $start_session_date = '01-04-' . $fromYear;
            $end_session_date = '31-03-' . $toYear;

            array_push($session_list, $holiday_sesssion_name);
            array_push($year_arr_from, $fromYear);
            array_push($year_arr_to, $toYear);


            $session_destails = [];
            $date_set_arr = [];

            for ($k = 0; $k < count($month_arr); $k++) {
                $tempYear = $k < 3 ? $toYear : $fromYear;
                $session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$k]]['dates'] = [];
                $session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$k]]['holidays'] = [];
                $session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$k]]['holidays_names'] = [];
                $session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$k]]['holidays_status'] = [];
                $session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$k]]['holidays_image'] = [];
                $session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$k]]['holidays_dates'] = [];
                $session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$k]]['holidays_dates_index'] = [];
            }

            $period = CarbonPeriod::create($start_session_date, $end_session_date);
            // Iterate over the period
            foreach ($period as $date) {

                if (
                    ($date->month > 3 && $date->year == $fromYear)
                    ||
                    ($date->month <= 3 && $date->year == $toYear)
                ) {

                    $indexNew = $date->month - 1;
                    $month_str = $month_arr[$indexNew];
                    if ($date->month == 2) {
                        $res = $this->isLeapYear($date->year);
                        $last_date = $res == true ? 29 : 28;
                    } else {
                        $last_date =  $last_date_arr[$indexNew];
                    }

                    if ((int)$date->format("N") < 7 && $date->day !=  $last_date) {
                        array_push($date_set_arr, $date->day);
                    } else {
                        $resArr = $this->helperCalenderMonthlyDateSetAll($date_set_arr, $date, $last_date, $session_destails[$holiday_sesssion_name][$date->year][$month_str]['dates']);
                        $session_destails[$holiday_sesssion_name][$date->year][$month_str]['dates'] = $resArr;
                        $date_set_arr = [];
                    }
                }
            }

            foreach ($holidays as $each_holiday) {

                if ($each_holiday->holiday_session_id == $holiday_sesssion_id) {

                    $holiday_start_date = $each_holiday->start_date ?? '';
                    $holiday_end_date = $each_holiday->end_date ?? '';

                    $period = CarbonPeriod::create($holiday_start_date, $holiday_end_date);
                    // Iterate over the period
                    foreach ($period as $date) {

                        $index = $date->month - 1;
                        $tempYear = $index < 3 ? $toYear : $fromYear;
                        array_push($session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$index]]['holidays'], $date->day);
                        array_push($session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$index]]['holidays_names'], $each_holiday->holiday_name);
                        array_push($session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$index]]['holidays_status'], $each_holiday->status);
                        array_push($session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$index]]['holidays_image'], $each_holiday->holiday_image ?? '/images/holiday_default.jpg');
                        array_push($session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$index]]['holidays_dates'], $date->format('F d / Y'));
                        array_push($session_destails[$holiday_sesssion_name][$tempYear][$month_arr[$index]]['holidays_dates_index'], $holidays_dates_index);

                        array_push($global_holiday_index, $holidays_dates_index);

                        $holidays_dates_index++;
                    }
                }
            }

            array_push($holiday_arr, $session_destails);
        }


        return response()->json([
            'message' => "Holidays retrived Sucessfully",
            'success' => true,
            'holidays' => $holidays,
            'holiday_arr' => $holiday_arr,
            'global_holiday_index' => $global_holiday_index,
            'month_arr_from' => $month_arr_from,
            'month_arr_to' => $month_arr_to,
            'year_arr_from' => $year_arr_from,
            'year_arr_to' => $year_arr_to,
            'session_list' => $session_list
        ]);
    }
    public function isLeapYear($year)
    {

        if (($year % 400 == 0) || (($year % 100 == 0) && ($year % 4 == 0))) {
            return true;
        } else {
            return false;
        }
    }
    public function helperCalenderMonthlyDateSetAll($date_set_arr, $date, $last_date, $dateSetArrAll): array
    {

        if (count($date_set_arr) <= 6) {

            $newArr = [];
            array_push($date_set_arr, $date->day);
            $remain = 7 - count($date_set_arr);
            if ($date->day != $last_date) {
                for ($j = 0; $j < $remain; $j++) {
                    array_push($newArr, 0);
                }
                for ($i = 0; $i < count($date_set_arr); $i++) {
                    array_push($newArr, $date_set_arr[$i]);
                }
                $date_set_arr = [];
                $date_set_arr = $newArr;
            } else {

                for ($j = 0; $j < $remain; $j++) {
                    array_push($date_set_arr, 0);
                }
            }
        }

        array_push($dateSetArrAll, $date_set_arr);

        if ($date->day == $last_date) {

            if (count($dateSetArrAll) < 6) {
                $blanck_arr = [0, 0, 0, 0, 0, 0, 0];
                array_push($dateSetArrAll, $blanck_arr);
            }
        }

        return $dateSetArrAll ?? [];
    }
    public function store(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id ?? null;
        if (! $user->hasPermission('create_holidays')) {
            return response()->json([
                'message' => 'Unauthorized: You do not have permission to create holidays.',
                'success' => false,
            ], 403);
        }
        $holiday_session = $request->holiday_session ?? '';
        $create_status = (int) ($request->create_status ?? 0);

        if (!$holiday_session) {
            return response()->json(['errors' => ['holiday_session' => ['Select the holiday session properly!.']]], 422);
        }

        $arr = explode('-', $holiday_session);
        if (count($arr) !== 2) {
            return response()->json(['errors' => ['holiday_session' => ['Please provide valid session!.']]], 422);
        }

        if ($create_status === 1) {
            $exists = Holiday::where('holiday_session', $holiday_session)
                ->where('tenant_id', $tenantId)
                ->exists();
            if ($exists) {
                return response()->json(['errors' => ['holiday_session' => ['This holiday session already exists, please update.']]], 422);
            }
        }

        $start_session_date = Carbon::createFromFormat('d-m-Y', '01-04-' . $arr[0]);
        $end_session_date = Carbon::createFromFormat('d-m-Y', '31-03-' . $arr[1]);

        $allowedExtensions = ['jpg', 'jpeg', 'png'];
        $files = $request->allFiles();

        $indexes = [];
        foreach ($request->all() as $key => $value) {
            if (preg_match('/^holiday_name(\d+)$/', $key, $matches)) {
                $indexes[] = $matches[1];
            }
        }

        if (empty($indexes)) {
            return response()->json(['message' => 'No holidays data provided.'], 422);
        }

        $session_data = HolidaySession::firstOrCreate(
            ['session_name' => $holiday_session],
            ['value' => (int) $arr[1]]
        );
        $holiday_session_id = $session_data->_id ?? '';
        $session_value = (int) ($session_data->value ?? 0);

        $dataMessage = null;

        foreach ($indexes as $index) {
            $holiday_name = $request->input("holiday_name$index", '');
            $holiday_from = $request->input("holiday_from$index", '');
            $holiday_to = $request->input("holiday_to$index", '');
            $holiday_image = $request->input("holiday_image$index", '');
            $holiday_id = $request->input("holiday_id$index", null);
            $status = $request->input("status$index", true);

            // Validations...
            if (!preg_match('/^[\pL\s]+$/u', $holiday_name)) {
                return response()->json(['errors' => ['holiday_name' => ["Enter proper holiday name, $holiday_name."]]], 422);
            }
            if (!$holiday_from || !$holiday_to) {
                return response()->json(['errors' => ['holiday_date' => ["Enter valid holiday dates for $holiday_name."]]], 422);
            }

            $startDate = Carbon::create($holiday_from);
            $endDate = Carbon::create($holiday_to);

            if ($startDate->gt($endDate)) {
                return response()->json(['errors' => ['holiday_date' => ['Start date must be before or equal to end date.']]], 422);
            }

            if (
                $startDate->lt($start_session_date) || $startDate->gt($end_session_date) ||
                $endDate->lt($start_session_date) || $endDate->gt($end_session_date)
            ) {
                return response()->json(['errors' => ['holiday_date' => ["Dates must be within session ($holiday_session)."]]], 422);
            }

            // === Duplicate date check integration ===

            $duplicateHolidayNames = $this->checkDuplicateDatesInFormInput($request, $indexes, $index);

            if (!empty($duplicateHolidayNames)) {
                $list = implode(', ', $duplicateHolidayNames);
                return response()->json([
                    'errors' => [
                        'holiday_date' => [
                            "You have entered duplicate holiday dates overlapping with: $list."
                        ]
                    ]
                ], 422);
            }


            // === End duplicate check ===

            // File upload handling
            $fileKey = "file$index";
            $path = $holiday_image;
            if (isset($files[$fileKey]) && $files[$fileKey]->isValid()) {
                $ext = strtolower($files[$fileKey]->getClientOriginalExtension());
                if (!in_array($ext, $allowedExtensions)) {
                    return response()->json(['errors' => ['holiday_image' => ["Invalid file extension for $holiday_name."]]], 422);
                }
                $path = '/storage/' . $files[$fileKey]->storeAs('holidayImage', uniqid() . '.' . $ext, 'public');
            }

            $period = CarbonPeriod::create($startDate, $endDate);
            $totalDays = iterator_count($period);
            $timeOff = 0;
            foreach ($period as $date) {
                if (!$date->isWeekend()) {
                    $timeOff++;
                }
            }
            $timeOff = max($timeOff, 1);

            $timeOffText = $totalDays <= 1 ? "$timeOff Day" : "$timeOff Days";
            $dayText = $totalDays <= 1 ? $startDate->format('l') : $startDate->format('l') . '-' . $endDate->format('l');
            $dateText = $totalDays <= 1 ? $startDate->format('F d, Y') : $startDate->format('F d, Y') . ' - ' . $endDate->format('F d, Y');

            if ($holiday_id) {
                Holiday::find($holiday_id)->update([
                    'holiday_name' => $holiday_name,
                    'holiday_image' => $path,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'holiday_session' => $holiday_session,
                    'holiday_session_id' => $holiday_session_id,
                    'holiday_session_value' => $session_value,
                    'date' => $dateText,
                    'day' => $dayText,
                    'time_off' => $timeOffText,
                    'total_days' => $totalDays,
                    'status' => (bool) $status,
                    'tenant_id' => $tenantId,
                ]);
                $dataMessage = "Holidays Updated Successfully";
            } else {
                Holiday::create([
                    'holiday_name' => $holiday_name,
                    'holiday_image' => $path,
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'holiday_session' => $holiday_session,
                    'holiday_session_id' => $holiday_session_id,
                    'holiday_session_value' => $session_value,
                    'date' => $dateText,
                    'day' => $dayText,
                    'time_off' => $timeOffText,
                    'total_days' => $totalDays,
                    'status' => (bool) $status,
                    'tenant_id' => $tenantId,
                ]);
                $dataMessage = "Holidays Uploaded Successfully";
            }
        }

        return response()->json([
            'message' => "Holidays Saved Successfully",
            'success' => true,
            'data' => $dataMessage,
        ]);
    }


    public function checkDuplicateDatesInFormInput(Request $request, array $indexes, int $currentIndex): array
    {
        Log::info("Checking duplicate dates for index: $currentIndex");
        $duplicateHolidayNames = [];

        // Parse current holiday dates safely
        try {
            $currentFrom = Carbon::parse($request->input("holiday_from$currentIndex"));
            $currentTo = Carbon::parse($request->input("holiday_to$currentIndex"));
        } catch (\Exception $e) {
            // Invalid date format - treat as no duplicates
            return [];
        }

        foreach ($indexes as $index) {
            if ($index == $currentIndex) {
                continue; // Skip self
            }

            $otherFromStr = $request->input("holiday_from$index");
            $otherToStr = $request->input("holiday_to$index");

            if (empty($otherFromStr) || empty($otherToStr)) {
                continue;  // ignore incomplete records
            }

            try {
                $otherFrom = Carbon::parse($otherFromStr);
                $otherTo = Carbon::parse($otherToStr);
            } catch (\Exception $e) {
                continue;  // skip invalid date
            }

            // Check overlap: if currentFrom <= otherTo AND currentTo >= otherFrom
            if ($currentFrom->lte($otherTo) && $currentTo->gte($otherFrom)) {
                $holidayName = $request->input("holiday_name$index", '');
                if ($holidayName && !in_array($holidayName, $duplicateHolidayNames)) {
                    $duplicateHolidayNames[] = $holidayName;
                }
            }
        }

        return $duplicateHolidayNames;
    }

    public function fetchSessionWiseHolidayData(Request $request)
    {

        $session_data = $request->session ?? '';

        $holidays = Holiday::where(function ($query) use ($request, $session_data) {
            $user = $request->user();
            if ($user->role_id == 5 || $user->role_id == 4) {
                $query->where('status', true);
            }

            if ($session_data != '') {
                $query->where('holiday_session', $session_data);
            }
        })
            ->oldest('start_date')->get();

        return response()->json([
            'message' => "Holidays session wise data retrived Sucessfully",
            'success' => true,
            'holidays' => $holidays,
        ]);
    }
}
