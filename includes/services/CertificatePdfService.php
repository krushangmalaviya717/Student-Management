<?php
/**
 * CertificatePdfService
 * Pure-PHP, zero-dependency landscape A4 PDF certificate generator for course completion,
 * plus HMAC-signed public URL generation for Meta WhatsApp document templates.
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../functions.php';

class CertificatePdfService
{
    /**
     * Generate an HMAC signature for a student's certificate PDF URL.
     */
    public static function signStudentId(int $studentId): string
    {
        return hash_hmac('sha256', 'cert_pdf_' . $studentId, API_SECRET_KEY);
    }

    /**
     * Verify HMAC signature for a student's certificate PDF URL.
     */
    public static function verifySignature(int $studentId, string $sig): bool
    {
        if ($studentId <= 0 || $sig === '') {
            return false;
        }
        return hash_equals(self::signStudentId($studentId), $sig);
    }

    /**
     * Build the public signed URL for Meta WhatsApp API to fetch the certificate PDF.
     */
    public static function getPublicPdfUrl(int $studentId): string
    {
        $base = rtrim((string)env('APP_PUBLIC_URL', ''), '/');
        if ($base === '') {
            $appUrl = defined('APP_URL') ? rtrim((string)APP_URL, '/') : '';
            if ($appUrl !== '' && stripos($appUrl, 'localhost') === false && stripos($appUrl, '127.0.0.1') === false) {
                $base = $appUrl;
            } else {
                $base = 'https://devangistudent.com';
            }
        }
        $sig = self::signStudentId($studentId);
        return "{$base}/api/certificate_pdf.php?id={$studentId}&sig={$sig}";
    }

    /**
     * Fetch student details and render binary PDF string.
     */
    public static function generateForStudent(int $studentId): string
    {
        $pdo = db();
        $stmt = $pdo->prepare(
            "SELECT s.*, b.name AS batch_name
             FROM students s
             LEFT JOIN batches b ON s.joined_batch_id = b.id
             WHERE s.id = ?
             LIMIT 1"
        );
        $stmt->execute([$studentId]);
        $st = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$st) {
            throw new RuntimeException('Student not found.');
        }

        $businessName = strtoupper(self::ascii((string)get_setting('business_name', 'DEVANGI SEWING CLASSES')));
        $studentName = self::ascii((string)($st['name'] ?? 'Student'));
        $regNo = self::ascii((string)($st['registration_no'] ?: ($st['form_no'] ?: ('ID-' . $studentId))));
        $batchName = self::ascii((string)($st['batch_name'] ?? 'Regular Sewing & Tailoring Batch'));
        $startDate = !empty($st['entry_date']) ? date('d M Y', strtotime($st['entry_date'])) : '-';
        $endDate = !empty($st['final_expiry_date']) ? date('d M Y', strtotime($st['final_expiry_date'])) : date('d M Y');
        $certNo = 'DSC-CERT-' . str_pad((string)$st['id'], 5, '0', STR_PAD_LEFT);
        $issuedDate = date('d M Y');

        return self::renderLandscapePdf([
            'business_name' => $businessName,
            'student_name' => $studentName,
            'reg_no' => $regNo,
            'batch_name' => $batchName,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'cert_no' => $certNo,
            'issued_date' => $issuedDate,
        ]);
    }

    /**
     * Sanitize text to WinAnsi/ASCII-safe printable string for standard PDF Type1 fonts.
     */
    private static function ascii(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text));
        if (function_exists('iconv')) {
            $conv = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if ($conv !== false && $conv !== '') {
                $text = $conv;
            }
        }
        $text = preg_replace('/[^\x20-\x7E]/', '', $text);
        return $text !== '' ? $text : 'Student';
    }

    /**
     * Escape string literal for PDF content stream.
     */
    private static function pdfEsc(string $s): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    /**
     * Approximate Helvetica text width in points for centering.
     */
    private static function approxWidth(string $text, float $fontSize, bool $bold = false): float
    {
        $factor = $bold ? 0.54 : 0.48;
        return strlen($text) * $fontSize * $factor;
    }

    /**
     * Build centered text command on A4 landscape (width = 841.89 pt).
     */
    private static function centerText(string $text, float $y, float $fontSize, string $fontKey = 'F1', string $rgb = '0.06 0.09 0.16'): string
    {
        $pageW = 841.89;
        $bold = ($fontKey === 'F2');
        $w = self::approxWidth($text, $fontSize, $bold);
        $x = max(50.0, ($pageW - $w) / 2.0);
        $esc = self::pdfEsc($text);
        return sprintf(
            "BT /%s %.2F Tf %s rg %.2F %.2F Td (%s) Tj ET\n",
            $fontKey,
            $fontSize,
            $rgb,
            $x,
            $y,
            $esc
        );
    }

    /**
     * Render a clean landscape A4 PDF 1.4 document.
     */
    private static function renderLandscapePdf(array $d): string
    {
        $W = 841.89;
        $H = 595.28;

        $stream = "";
        // Subtle cream background
        $stream .= "0.996 0.992 0.976 rg 0 0 841.89 595.28 re f\n";
        // Outer navy border
        $stream .= "0.118 0.227 0.541 RG 4 w 24 24 793.89 547.28 re S\n";
        // Inner gold border
        $stream .= "0.706 0.325 0.035 RG 1.5 w 34 34 773.89 527.28 re S\n";
        // Top decorative accent bar
        $stream .= "0.118 0.227 0.541 rg 34 526 773.89 35.28 re f\n";

        // Header inside bar
        $stream .= self::centerText($d['business_name'], 538.0, 14.0, 'F2', '1 1 1');

        // Title
        $stream .= self::centerText('CERTIFICATE OF COMPLETION', 462.0, 28.0, 'F2', '0.118 0.227 0.541');
        // Gold divider line
        $stream .= "0.706 0.325 0.035 RG 2 w 270 446 m 571.89 446 l S\n";

        $stream .= self::centerText('THIS IS TO CERTIFY THAT', 410.0, 12.0, 'F1', '0.35 0.40 0.48');

        // Student Name
        $stream .= self::centerText($d['student_name'], 360.0, 26.0, 'F2', '0.06 0.09 0.16');
        // Underline under student name
        $stream .= "0.75 0.78 0.84 RG 1 w 210 346 m 631.89 346 l S\n";

        $stream .= self::centerText('Registration No: ' . $d['reg_no'], 322.0, 11.5, 'F1', '0.35 0.40 0.48');
        $stream .= self::centerText('has successfully completed the Sewing & Tailoring Course in', 284.0, 13.0, 'F1', '0.20 0.25 0.33');
        $stream .= self::centerText($d['batch_name'], 252.0, 17.0, 'F2', '0.706 0.325 0.035');
        $stream .= self::centerText(
            'Course Duration: ' . $d['start_date'] . '  to  ' . $d['end_date'],
            216.0,
            12.5,
            'F1',
            '0.20 0.25 0.33'
        );

        // Footer meta & signatures
        $stream .= "0.82 0.84 0.88 RG 1 w 70 125 m 250 125 l S\n";
        $stream .= "BT /F1 10.5 Tf 0.35 0.40 0.48 rg 70 108 Td (" . self::pdfEsc('Certificate No: ' . $d['cert_no']) . ") Tj ET\n";
        $stream .= "BT /F1 10.5 Tf 0.35 0.40 0.48 rg 70 92 Td (" . self::pdfEsc('Issued On: ' . $d['issued_date']) . ") Tj ET\n";

        $stream .= "0.118 0.227 0.541 RG 1.2 w 580 125 m 770 125 l S\n";
        $stream .= "BT /F2 11 Tf 0.118 0.227 0.541 rg 612 108 Td (Authorized Signatory) Tj ET\n";
        $stream .= "BT /F1 9.5 Tf 0.35 0.40 0.48 rg 602 92 Td (" . self::pdfEsc($d['business_name']) . ") Tj ET\n";

        // Assemble PDF objects
        $objects = [];
        $objects[] = "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
        $objects[] = "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
        $objects[] = sprintf(
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>\nendobj\n",
            $W,
            $H
        );
        $objects[] = "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
        $objects[] = "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>\nendobj\n";
        $objects[] = "6 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream\nendobj\n";

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= $obj;
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefOffset . "\n%%EOF\n";
        return $pdf;
    }
}
