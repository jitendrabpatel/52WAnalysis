<?php

namespace App\Services\Research;

use App\Services\Compliance;
use RuntimeException;
use ZipArchive;

/**
 * Writes a research report as a Word (.docx) file in the house style of the hand-made reports
 * (navy and gold, Calibri, banded tables). A .docx is a zip of XML parts, written here directly so
 * no extra library is needed.
 */
class ResearchReportDocx
{
    private const NAVY = '1B2A4A';

    private const GOLD = 'C9A84C';

    private const DARK = '333333';

    private const GREY = '666666';

    private const BAND = 'F8F6F0';

    private const STATUS_COLOURS = ['Pass' => '1E8445', 'Watch' => 'E67E22', 'Flag' => 'C0392B'];

    /**
     * @param  array<string, mixed>  $report  as shown to the user (admin-only blocks already removed for clients)
     * @return string path of the written file
     */
    public function write(array $report, string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the Word file.');
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>'.$this->e($report['stock']['name'].' – Equity Research Report').'</dc:title><dc:creator>InvestingIQ Research Desk</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">'.gmdate('Y-m-d\TH:i:s\Z').'</dcterms:created></cp:coreProperties>');
        $zip->addFromString('word/styles.xml', $this->styles());
        $zip->addFromString('word/document.xml', $this->document($report));
        $zip->close();

        return $path;
    }

    private function document(array $report): string
    {
        $body = $this->cover($report);
        foreach ($report['sections'] as $section) {
            $body .= $this->sectionHeading($section['number'], $section['title'], $section['status']);
            foreach ($section['blocks'] as $block) {
                if (($block['ai'] ?? false) && $block['type'] === 'heading') {
                    $body .= $this->paragraph('AI ANALYST VIEW – judgement and outside context; check before relying on it', bold: true, colour: '6D28D9', size: 15, before: 160);
                }
                $body .= $this->block($block);
            }
        }
        $body .= $this->sectionHeading(21, 'Sources & Disclosures', 'data');
        foreach ($report['sources'] as $source) {
            $body .= $this->paragraph('▸ '.$source['name'].($source['url'] ? ' – '.$source['url'] : ''), size: 18);
        }
        if (($report['registered'] ?? false) && ($report['shows_admin'] ?? false)) {
            foreach (app(Compliance::class)->disclosureLines([(string) $report['stock']['symbol']]) as $line) {
                $body .= $this->paragraph($line, colour: self::GREY, size: 16);
            }
            $body .= $this->paragraph('Figures marked "'.ResearchReportBuilder::AWAITING.'" were not available in machine-readable sources and must be checked in the linked primary documents.', italic: true, colour: self::GREY, size: 16);
        } else {
            $body .= $this->paragraph('This report presents published data, calculations and model illustrations for information only. It is not investment advice or a research recommendation. InvestingIQ is not registered with SEBI as a Research Analyst or Investment Adviser. Figures marked "'.ResearchReportBuilder::AWAITING.'" were not available in machine-readable sources and must be checked in the linked primary documents.', italic: true, colour: self::GREY, size: 16);
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1000" w:right="1000" w:bottom="1000" w:left="1000" w:header="500" w:footer="500" w:gutter="0"/></w:sectPr></w:body></w:document>';
    }

    private function cover(array $report): string
    {
        $stock = $report['stock'];
        $cover = $report['cover'];
        $xml = $this->paragraph('◆  EQUITY RESEARCH REPORT  ◆', bold: true, colour: self::GOLD, size: 20, align: 'center');
        $xml .= $this->paragraph(mb_strtoupper($stock['name']), bold: true, colour: self::NAVY, size: 40, align: 'center');
        $xml .= $this->paragraph(implode('  |  ', array_filter(['NSE: '.$stock['symbol'], $stock['isin'] ? 'ISIN: '.$stock['isin'] : null, $stock['sector'], $stock['board']])), colour: self::GREY, size: 18, align: 'center');
        $xml .= $this->rule();

        $headers = ['Price', 'Market cap', 'P/E', 'Score', 'Technical'];
        $values = [
            $cover['price'] ? '₹'.number_format((float) $cover['price'], 0) : '—',
            $cover['market_cap_cr'] ? '₹'.number_format((float) $cover['market_cap_cr']).' cr' : '—',
            $cover['pe'] ? number_format((float) $cover['pe'], 1).'x' : '—',
            $cover['overall_score'] !== null ? $cover['overall_score'].' / 10' : '—',
            $cover['technical'] ?? '—',
        ];
        if (($report['shows_admin'] ?? false) && $cover['rating']) {
            array_unshift($headers, 'Rating', 'Fair value', 'Upside');
            array_unshift($values, $cover['rating'], '₹'.number_format((float) $cover['target']), sprintf('%+.1f%%', $cover['upside_pct']));
        }
        $xml .= $this->table($headers, [$values], header: true, center: true);
        $xml .= $this->paragraph('Report date: '.date('d F Y', strtotime($report['generated_at'])).'  |  Horizon: '.$cover['horizon'].'  |  Risk profile: '.$cover['risk'], colour: self::GREY, size: 16, align: 'center');

        return $xml;
    }

    private function block(array $block): string
    {
        return match ($block['type']) {
            'paragraph' => $this->paragraph($block['text']).(isset($block['source']) ? $this->paragraph('Source: '.$block['source'], italic: true, colour: self::GREY, size: 15) : ''),
            'heading' => $this->paragraph($block['text'], bold: true, colour: self::NAVY, size: 22, before: 160),
            'bullets' => implode('', array_map(fn ($item) => $this->paragraph('▸  '.$item, indent: 240), $block['items'])),
            'metrics' => $this->table(['Metric', 'Value'], array_map(fn ($item) => [$item[0], $item[1]], $block['items']), header: true, firstColumnBold: true, gold: (bool) ($block['admin'] ?? false)),
            'table' => $this->table($block['headers'], $block['rows'], header: true, firstColumnBold: true).(! empty($block['note']) ? $this->paragraph($block['note'], italic: true, colour: self::GREY, size: 15) : ''),
            'checks' => $this->table(['Check', 'Status', 'Detail'], array_map(fn ($check) => [$check['check'], $check['status'], $check['detail']], $block['items']), header: true, firstColumnBold: true, statusColumn: 1),
            'columns' => $this->columns($block),
            'callout' => $this->callout($block['title'], $block['text']),
            'awaiting' => $this->awaiting($block),
            'tagged' => implode('', array_map(fn ($item) => $this->paragraph('▸  '.$item['text'].'  ['.(['company' => 'Company data', 'web' => 'Web'][$item['source']] ?? 'AI knowledge').']', indent: 240), $block['items'])),
            'source' => $this->paragraph($block['text'].(! empty($block['url']) ? ' '.$block['url'] : ''), italic: true, colour: '2E5C8A', size: 15),
            default => '',
        };
    }

    private function columns(array $block): string
    {
        $xml = '';
        foreach ($block['columns'] as $column) {
            $xml .= $this->paragraph($column['title'], bold: true, colour: $column['tone'] === 'positive' ? '1E8445' : 'C0392B', size: 20, before: 120);
            foreach ($column['items'] as $item) {
                $xml .= $this->paragraph('▸  '.$item, indent: 240);
            }
        }

        return $xml.(! empty($block['note']) ? $this->paragraph($block['note'], italic: true, colour: self::GREY, size: 15) : '');
    }

    private function awaiting(array $block): string
    {
        $xml = $this->paragraph(ResearchReportBuilder::AWAITING.': '.$block['text'], italic: true, colour: self::GREY);
        foreach ($block['links'] ?? [] as $link) {
            $xml .= $this->paragraph('↗  '.$link['title'].' – '.$link['url'], colour: '2E5C8A', size: 15, indent: 240);
        }

        return $xml;
    }

    private function callout(string $title, string $text): string
    {
        $cell = $this->paragraph($title, bold: true, colour: self::NAVY, size: 20).$this->paragraph($text);

        return '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'.$this->border('top', self::GOLD, 12).$this->border('left', self::GOLD, 12).$this->border('bottom', self::GOLD, 12).$this->border('right', self::GOLD, 12).'</w:tblBorders></w:tblPr><w:tr><w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="FBF6E9"/></w:tcPr>'.$cell.'</w:tc></w:tr></w:tbl>'.$this->paragraph('', size: 8);
    }

    private function sectionHeading(int $number, string $title, string $status): string
    {
        $runs = $this->run($number.'.  ', bold: true, colour: self::GOLD, size: 28).$this->run(mb_strtoupper($title), bold: true, colour: self::NAVY, size: 28);
        if ($status === 'awaiting') {
            $runs .= $this->run('   ('.ResearchReportBuilder::AWAITING.')', italic: true, colour: self::GREY, size: 16);
        }

        return '<w:p><w:pPr><w:keepNext/><w:spacing w:before="360" w:after="120"/><w:pBdr>'.$this->border('bottom', self::GOLD, 12).'</w:pBdr></w:pPr>'.$runs.'</w:p>';
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, string|int|float|null>>  $rows
     */
    private function table(array $headers, array $rows, bool $header = true, bool $firstColumnBold = false, bool $center = false, ?int $statusColumn = null, bool $gold = false): string
    {
        $borders = '<w:tblBorders>'.$this->border('top', self::NAVY, 4).$this->border('bottom', self::NAVY, 4).$this->border('insideH', 'DDDDDD', 4).'</w:tblBorders>';
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/>'.$borders.'<w:tblCellMar><w:top w:w="40" w:type="dxa"/><w:left w:w="80" w:type="dxa"/><w:bottom w:w="40" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr>';
        if ($header) {
            $xml .= '<w:tr><w:trPr><w:tblHeader/></w:trPr>';
            foreach ($headers as $heading) {
                $xml .= '<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="'.($gold ? self::GOLD : self::NAVY).'"/></w:tcPr>'.$this->paragraph((string) $heading, bold: true, colour: 'FFFFFF', size: 17, align: $center ? 'center' : null, after: 0).'</w:tc>';
            }
            $xml .= '</w:tr>';
        }
        foreach (array_values($rows) as $r => $row) {
            $xml .= '<w:tr>';
            foreach (array_values($row) as $i => $cell) {
                $text = (string) ($cell ?? '—');
                $colour = $i === $statusColumn ? (self::STATUS_COLOURS[$text] ?? self::GREY) : self::DARK;
                $fill = $r % 2 === 1 ? '<w:shd w:val="clear" w:color="auto" w:fill="'.self::BAND.'"/>' : '';
                $xml .= '<w:tc><w:tcPr>'.$fill.'</w:tcPr>'.$this->paragraph($text, bold: ($firstColumnBold && $i === 0) || $i === $statusColumn, colour: $colour, size: 17, align: $center ? 'center' : null, after: 0).'</w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml.'</w:tbl>'.$this->paragraph('', size: 8);
    }

    private function rule(): string
    {
        return '<w:p><w:pPr><w:spacing w:after="120"/><w:pBdr>'.$this->border('bottom', self::GOLD, 18).'</w:pBdr></w:pPr></w:p>';
    }

    private function paragraph(string $text, bool $bold = false, bool $italic = false, string $colour = self::DARK, int $size = 19, ?string $align = null, int $indent = 0, int $before = 0, int $after = 80): string
    {
        $props = '<w:spacing w:before="'.$before.'" w:after="'.$after.'"/>'.($align ? '<w:jc w:val="'.$align.'"/>' : '').($indent ? '<w:ind w:left="'.$indent.'"/>' : '');

        return '<w:p><w:pPr>'.$props.'</w:pPr>'.($text === '' ? '' : $this->run($text, $bold, $italic, $colour, $size)).'</w:p>';
    }

    private function run(string $text, bool $bold = false, bool $italic = false, string $colour = self::DARK, int $size = 19): string
    {
        return '<w:r><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>'.($bold ? '<w:b/>' : '').($italic ? '<w:i/>' : '').'<w:color w:val="'.$colour.'"/><w:sz w:val="'.$size.'"/></w:rPr><w:t xml:space="preserve">'.$this->e($text).'</w:t></w:r>';
    }

    private function border(string $side, string $colour, int $size): string
    {
        return '<w:'.$side.' w:val="single" w:sz="'.$size.'" w:space="0" w:color="'.$colour.'"/>';
    }

    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/><w:sz w:val="19"/><w:color w:val="'.self::DARK.'"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="80" w:line="264" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style></w:styles>';
    }

    private function e(string $text): string
    {
        // Strip characters XML 1.0 does not allow, then escape.
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $text) ?? '';

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
