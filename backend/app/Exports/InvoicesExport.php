<?php

namespace App\Exports;

use App\Models\Invoice;
use App\Models\Student;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class InvoicesExport implements FromCollection, WithHeadings
{
    /** @param int[]|null $campusIds campuses whose students' bills are exported; null = every campus (super_admin), empty = none */
    public function __construct(private ?array $campusIds = [])
    {
    }

    public function collection()
    {
        return Invoice::query()
            ->when($this->campusIds !== null, fn ($q) => $q->whereIn('StudentID', Student::query()->whereIn('CampusID', $this->campusIds)->select('id')))
            ->get([
            'id',
            'StudentID',
            'StudentClassID',
            'IssueDate',
            'DueDate',
            'TotalAmount',
            'PaidAmount',
            'Status',
            'Note',
            'created_at',
        ])->each(fn ($invoice) => $invoice->Note = \App\Services\Billing\InvoiceNumber::visibleNote($invoice->Note)); // the number tag is bookkeeping
    }

    public function headings(): array
    {
        return [
            'id',
            'student_id',
            'student_class_id',
            'issue_date',
            'due_date',
            'total_amount',
            'paid_amount',
            'status',
            'note',
            'created_at',
        ];
    }
}
