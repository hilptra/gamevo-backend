<?php

namespace App\Http\Requests\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DashboardIndexRequest extends FormRequest
{
    private const MAX_RANGE_DAYS = 1826;

    private const MAX_DAY_GROUP_DAYS = 366;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'compare_from' => ['nullable', 'date_format:Y-m-d', 'required_with:compare_to'],
            'compare_to' => ['nullable', 'date_format:Y-m-d', 'required_with:compare_from', 'after_or_equal:compare_from'],
            'group_by' => ['nullable', 'in:day,week,month,year'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $timezone = (string) config('app.timezone', 'UTC');
            $now = CarbonImmutable::now($timezone);

            $fromStr = $this->validated('from');
            $toStr = $this->validated('to');

            $toDate = is_string($toStr)
                ? CarbonImmutable::createFromFormat('Y-m-d', $toStr, $timezone)->startOfDay()
                : $now->startOfDay();
            $fromDate = is_string($fromStr)
                ? CarbonImmutable::createFromFormat('Y-m-d', $fromStr, $timezone)->startOfDay()
                : $toDate->subDays(29);

            if ($fromDate->gt($toDate)) {
                $validator->errors()->add('to', 'Tanggal akhir harus sama atau setelah tanggal awal.');

                return;
            }

            $spanDays = (int) $fromDate->diffInDays($toDate) + 1;
            if ($spanDays > self::MAX_RANGE_DAYS) {
                $validator->errors()->add('to', 'Rentang periode maksimal adalah 5 tahun (1826 hari).');

                return;
            }

            $groupBy = $this->validated('group_by');
            if ($groupBy === 'day' && $spanDays > self::MAX_DAY_GROUP_DAYS) {
                $validator->errors()->add('group_by', 'Pengelompokan harian maksimal untuk rentang 366 hari.');
            }

            $compareFromStr = $this->validated('compare_from');
            $compareToStr = $this->validated('compare_to');

            if (is_string($compareFromStr) && is_string($compareToStr)) {
                $compareFrom = CarbonImmutable::createFromFormat('Y-m-d', $compareFromStr, $timezone)->startOfDay();
                $compareTo = CarbonImmutable::createFromFormat('Y-m-d', $compareToStr, $timezone)->startOfDay();

                if ((int) $compareFrom->diffInDays($compareTo) + 1 > self::MAX_RANGE_DAYS) {
                    $validator->errors()->add('compare_to', 'Rentang periode pembanding maksimal adalah 5 tahun (1826 hari).');
                }
            }
        });
    }
}
