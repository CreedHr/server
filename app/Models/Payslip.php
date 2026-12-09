<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class Payslip extends BaseModel
{
    use HasFactory;

    protected $fillable = [
        'payroll_entry_id',
        'employee_id',
        'payslip_number',
        'pay_period_start',
        'pay_period_end',
        'pay_date',
        'file_path',
        'status',
        'sent_at',
        'downloaded_at',
        'created_by'
    ];

    protected $casts = [
        'pay_period_start' => 'date',
        'pay_period_end' => 'date',
        'pay_date' => 'date',
        'sent_at' => 'datetime',
        'downloaded_at' => 'datetime',
    ];

    /**
     * Get the payroll entry.
     */
    public function payrollEntry()
    {
        return $this->belongsTo(PayrollEntry::class);
    }

    /**
     * Get the employee.
     */
    public function employee()
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    /**
     * Get the user who created the payslip.
     */
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Generate payslip number.
     */
    public static function generatePayslipNumber($employeeId, $payDate)
    {
        $date = \Carbon\Carbon::parse($payDate);
        $prefix = 'PS-' . $date->format('Ym') . '-';
        $employeeCode = str_pad($employeeId, 4, '0', STR_PAD_LEFT);
        
        return $prefix . $employeeCode;
    }

    /** The company's light logo as a data URI for PDFs (no file-system access needed by the PDF engine). */
    public static function logoDataUri(int $companyId): ?string
    {
        $path = \Illuminate\Support\Facades\DB::table('settings')->where('user_id', $companyId)->where('key', 'logoLight')->value('value');
        if (! $path || ! \Illuminate\Support\Facades\Storage::disk('public')->exists($path)) {
            return null;
        }
        $ext = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
        $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'][$ext] ?? null;

        return $mime ? 'data:' . $mime . ';base64,' . base64_encode((string) \Illuminate\Support\Facades\Storage::disk('public')->get($path)) : null;
    }

    /**
     * Generate PDF payslip.
     */
    public function generatePDF()
    {
        $payrollEntry = $this->payrollEntry()->with(['employee', 'payrollRun'])->first();
        
        if (!$payrollEntry) {
            throw new \Exception('Payroll entry not found');
        }

        $data = [
            'payslip' => $this,
            'payrollEntry' => $payrollEntry,
            'employee' => $payrollEntry->employee,
            'payrollRun' => $payrollEntry->payrollRun,
            'earnings' => $payrollEntry->earnings_breakdown ?? [],
            'deductions' => $payrollEntry->deductions_breakdown ?? [],
        ];

        // company name + logo (Settings → Brand) on the payslip header
        $companyId = companyId((int) $payrollEntry->employee_id) ?? 0;
        $data['companyName'] = \Illuminate\Support\Facades\DB::table('users')->where('id', $companyId)->value('name');
        $data['companyLogo'] = self::logoDataUri($companyId);

        // statutory engine entries (PF / ESIC / PT / TDS lines) use the statutory payslip
        if ((int) ($payrollEntry->engine ?? 1) === 2) {
            $data['lines'] = json_decode((string) $payrollEntry->getRawOriginal('lines'), true) ?: [];
            $data['employeeRecord'] = \Illuminate\Support\Facades\DB::table('employees')->where('user_id', $payrollEntry->employee_id)->first();
        }
        $pdf = Pdf::loadView((int) ($payrollEntry->engine ?? 1) === 2 ? 'payslips.statutory' : 'payslips.template', $data);
        
        $fileName = 'payslip-' . $this->payslip_number . '.pdf';
        $filePath = 'payslips/' . $fileName;
        
        // salary data is confidential: payslips live on the private disk and are only streamed after an access check
        Storage::disk('local')->put($filePath, $pdf->output());
        
        $this->update(['file_path' => $filePath]);
        
        return $filePath;
    }

    /**
     * Get download URL.
     */
    public function getDownloadUrlAttribute()
    {
        if ($this->file_path) {
            return Storage::disk('public')->url($this->file_path);
        }
        
        return null;
    }

    /**
     * Mark as downloaded.
     */
    public function markAsDownloaded()
    {
        $this->update([
            'status' => 'downloaded',
            'downloaded_at' => now(),
        ]);
    }

    /**
     * Mark as sent.
     */
    public function markAsSent()
    {
        $this->update([
            'status' => 'sent',
            'sent_at' => now(),
        ]);
    }
}