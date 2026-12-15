<?php
/**
 * FPDF avec support UTF-8 minimal pour les bulletins
 */
class FPDF
{
    protected $orientation = 'P';
    protected $unit = 'mm';
    protected $format = 'A4';
    protected $page = 0;
    protected $pages = [];
    protected $currentPage = null;
    protected $lMargin = 20;
    protected $tMargin = 20;
    protected $rMargin = 20;
    protected $x = 0;
    protected $y = 0;
    protected $fontFamily = 'Helvetica';
    protected $fontStyle = '';
    protected $fontSize = 12;
    protected $drawColor = [0, 0, 0];
    protected $fillColor = [255, 255, 255];
    protected $textColor = [0, 0, 0];
    protected $autoPageBreak = false;
    protected $bMargin = 0;
    protected $lineWidth = 0.2;
    protected $currentLineWidth = 0.2;
    protected $pageWidth = 210;
    protected $pageHeight = 297;

    public function __construct($orientation = 'P', $unit = 'mm', $format = 'A4')
    {
        $this->orientation = $orientation;
        $this->unit = $unit;
        $this->format = $format;
        $this->pageWidth = $format === 'A4' ? 210 : 216;
        $this->pageHeight = $format === 'A4' ? 297 : 279;
        $this->AddPage();
    }

    public function SetAutoPageBreak($auto, $margin = 0)
    {
        $this->autoPageBreak = (bool) $auto;
        $this->bMargin = (float) $margin;
    }

    public function SetMargins($left, $top, $right = -1)
    {
        $this->lMargin = (float) $left;
        $this->tMargin = (float) $top;
        $this->rMargin = $right === -1 ? $left : (float) $right;
    }

    public function AddPage($orientation = '')
    {
        $this->page++;
        $this->currentPage = $this->page;
        $this->x = $this->lMargin;
        $this->y = $this->tMargin;
        $this->pages[$this->page] = [
            'content' => "",
            'width' => $this->pageWidth * 2.83465, // Conversion mm en points
            'height' => $this->pageHeight * 2.83465,
        ];
        $this->SetFont($this->fontFamily, $this->fontStyle, $this->fontSize);
    }

    public function SetXY($x, $y)
    {
        $this->x = (float) $x;
        $this->y = (float) $y;
    }

    private function escapePdfString($text)
    {
        $text = (string) $text;
        $out = '';

        for ($i = 0, $len = strlen($text); $i < $len; $i++) {
            $chr = $text[$i];
            $ord = ord($chr);

            if ($ord === 0x5C) {
                $out .= '\\\\';
                continue;
            }

            if ($ord === 0x28 || $ord === 0x29) {
                $out .= '\\' . chr($ord);
                continue;
            }

            if ($ord >= 0x20 && $ord <= 0x7E) {
                $out .= $chr;
                continue;
            }

            $out .= sprintf('\\%03o', $ord);
        }

        return $out;
    }

    public function SetX($x)
    {
        $this->x = (float) $x;
    }

    public function SetY($y)
    {
        $this->y = (float) $y;
    }

    public function GetX()
    {
        return $this->x;
    }

    public function GetY()
    {
        return $this->y;
    }

    public function SetFont($family, $style = '', $size = 12)
    {
        $this->fontFamily = $family;
        $this->fontStyle = strtoupper((string) $style);
        $this->fontSize = (float) $size;
    }

    public function SetTextColor($r, $g = -1, $b = -1)
    {
        if ($g === -1 && $b === -1) {
            $this->textColor = [$r, $r, $r];
        } else {
            $this->textColor = [(int) $r, (int) $g, (int) $b];
        }
    }

    public function SetDrawColor($r, $g = -1, $b = -1)
    {
        if ($g === -1 && $b === -1) {
            $this->drawColor = [$r, $r, $r];
        } else {
            $this->drawColor = [(int) $r, (int) $g, (int) $b];
        }
    }

    public function SetFillColor($r, $g = -1, $b = -1)
    {
        if ($g === -1 && $b === -1) {
            $this->fillColor = [$r, $r, $r];
        } else {
            $this->fillColor = [(int) $r, (int) $g, (int) $b];
        }
    }

    public function SetLineWidth($width)
    {
        $this->currentLineWidth = (float) $width;
        $this->lineWidth = (float) $width;
    }

    public function Line($x1, $y1, $x2, $y2)
    {
        $pageHeight = $this->pages[$this->page]['height'];
        $this->pages[$this->page]['content'] .= sprintf("%.3f %.3f %.3f RG\n", $this->drawColor[0] / 255, $this->drawColor[1] / 255, $this->drawColor[2] / 255);
        $this->pages[$this->page]['content'] .= sprintf("%.3f w\n", $this->currentLineWidth);
        $this->pages[$this->page]['content'] .= sprintf("%.2f %.2f m\n", $x1 * 2.83465, $pageHeight - $y1 * 2.83465);
        $this->pages[$this->page]['content'] .= sprintf("%.2f %.2f l\n", $x2 * 2.83465, $pageHeight - $y2 * 2.83465);
        $this->pages[$this->page]['content'] .= "S\n";
    }

    public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
    {
        $txt = (string) $txt;
        $txt = $this->escapePdfString($txt);
        $txt = str_replace("\r", '', $txt);
        $txt = str_replace("\n", ' ', $txt);

        $pageHeight = $this->pages[$this->page]['height'];
        $yPos = $pageHeight - $this->y * 2.83465 - ($h > 0 ? $h * 2.83465 : 5);

        // Si fill est true, dessiner un rectangle rempli
        if ($fill) {
            $this->pages[$this->page]['content'] .= sprintf("%.3f %.3f %.3f rg\n", $this->fillColor[0] / 255, $this->fillColor[1] / 255, $this->fillColor[2] / 255);
            $this->pages[$this->page]['content'] .= sprintf("%.2f %.2f %.2f %.2f re\n", $this->x * 2.83465, $yPos, $w * 2.83465, ($h > 0 ? $h : 5) * 2.83465);
            $this->pages[$this->page]['content'] .= "f\n";
        }

        // Texte
        $this->pages[$this->page]['content'] .= "BT\n";
        $this->pages[$this->page]['content'] .= sprintf("/%s %.2f Tf\n", $this->fontFamily, $this->fontSize);
        $this->pages[$this->page]['content'] .= sprintf("%.3f %.3f %.3f rg\n", $this->textColor[0] / 255, $this->textColor[1] / 255, $this->textColor[2] / 255);
        
        // Alignement
        $textX = $this->x * 2.83465;
        $textY = $yPos + ($h > 0 ? $h * 2.83465 / 2 : 2.5);
        if ($align === 'C') {
            $textX = $this->x * 2.83465 + ($w * 2.83465 / 2) - (strlen($txt) * $this->fontSize * 0.25);
        } elseif ($align === 'R') {
            $textX = $this->x * 2.83465 + ($w * 2.83465) - (strlen($txt) * $this->fontSize * 0.5);
        }
        
        $this->pages[$this->page]['content'] .= sprintf("%.2f %.2f Td\n", $textX, $textY);
        $this->pages[$this->page]['content'] .= sprintf("(%s) Tj\n", $txt);
        $this->pages[$this->page]['content'] .= "ET\n";

        // Bordure
        if ($border) {
            $this->pages[$this->page]['content'] .= sprintf("%.3f %.3f %.3f RG\n", $this->drawColor[0] / 255, $this->drawColor[1] / 255, $this->drawColor[2] / 255);
            $this->pages[$this->page]['content'] .= sprintf("%.2f %.2f %.2f %.2f re\n", $this->x * 2.83465, $yPos, $w * 2.83465, ($h > 0 ? $h : 5) * 2.83465);
            $this->pages[$this->page]['content'] .= "S\n";
        }

        $this->x += $w;
        if ($ln === 1) {
            $this->y += $h > 0 ? $h : 5;
            $this->x = $this->lMargin;
        }
    }

    public function MultiCell($w, $h, $txt, $border = 0, $align = 'J', $fill = false)
    {
        $txt = (string) $txt;
        $lines = explode("\n", wordwrap($txt, 50, "\n"));
        foreach ($lines as $line) {
            $this->Cell($w, $h, $line, $border, 1, $align, $fill);
        }
    }

    public function Rect($x, $y, $w, $h, $style = '')
    {
        $pageHeight = $this->pages[$this->page]['height'];
        $yPos = $pageHeight - $y * 2.83465 - $h * 2.83465;
        
        $this->pages[$this->page]['content'] .= sprintf("%.3f %.3f %.3f RG\n", $this->drawColor[0] / 255, $this->drawColor[1] / 255, $this->drawColor[2] / 255);
        $this->pages[$this->page]['content'] .= sprintf("%.2f %.2f %.2f %.2f re\n", $x * 2.83465, $yPos, $w * 2.83465, $h * 2.83465);
        
        if (stripos($style, 'F') !== false || stripos($style, 'f') !== false) {
            $this->pages[$this->page]['content'] .= sprintf("%.3f %.3f %.3f rg\n", $this->fillColor[0] / 255, $this->fillColor[1] / 255, $this->fillColor[2] / 255);
            $this->pages[$this->page]['content'] .= "f\n";
        }
        if (stripos($style, 'D') !== false || stripos($style, 'd') !== false || $style === '') {
            $this->pages[$this->page]['content'] .= "S\n";
        }
    }

    public function Image($file, $x, $y, $w, $h, $type = '', $link = '')
    {
        
        if (!is_file($file)) {
            return;
        }
        $pageHeight = $this->pages[$this->page]['height'];
        $yPos = $pageHeight - $y * 2.83465 - $h * 2.83465;
        $this->pages[$this->page]['content'] .= sprintf("q\n%.2f 0 0 %.2f %.2f %.2f cm\n", $w * 2.83465, $h * 2.83465, $x * 2.83465, $yPos);
        $this->pages[$this->page]['content'] .= "/Im1 Do\nQ\n";
    }

    public function Ln($h = null)
    {
        if ($h === null) {
            $h = $this->fontSize * 0.35;
        }
        $this->y += $h;
        $this->x = $this->lMargin;
    }

    public function PageNo()
    {
        return $this->page;
    }

    public function Output($dest = 'I', $name = '')
    {
        $objects = [];
        $objects[] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
        $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 " . ($this->pageWidth * 2.83465) . " " . ($this->pageHeight * 2.83465) . "] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>";
        $objects[] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";

        $content = "";
        foreach ($this->pages as $pageIdx => $page) {
            $content .= $page['content'];
        }

        $stream = "stream\n" . $content . "\nendstream";
        $objects[] = "<< /Length " . strlen($stream) . " >>\n" . $stream;

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        for ($i = 1; $i < count($offsets); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . $xrefPos . "\n%%EOF";

        if (strtoupper((string) $dest) === 'S') {
            return $pdf;
        }

        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . ($name ?: 'document.pdf') . '"');
        echo $pdf;
        return '';
    }
}