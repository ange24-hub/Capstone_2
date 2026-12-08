<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

class PopulationSpreadsheet
{
    public function download(array $report, string $section, string $title, string $filename)
    {
        if (isset($report['excel_template_id'])) {
            $template = \App\Models\PopulationReportTemplate::where('section', $section)->findOrFail($report['excel_template_id']);
            return app(PopulationTemplateLayout::class)->download($template, $report, $section, $filename);
        }
        return response($this->build($report, $section, $title), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'.xlsx"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function build(array $report, string $section, string $title): string
    {
        return $this->workbookBytes($this->sheets($report, $section, $title), $report);
    }

    public function templateTable(array $report, string $section): array
    {
        $sheets = $this->sheets($report, $section, PopulationSummary::SECTIONS[$section]);
        $table = reset($sheets);
        $table['rows'] = array_values(array_diff_key($table['rows'], array_flip($table['groupRows'] ?? [])));
        return $table;
    }

    public function blankTemplate(array $rows): string
    {
        $formatted = [];
        $merges = [];
        $width = max(5, ...array_map('count', $rows));
        $headingRow = 1;
        foreach ($rows as $index => $values) {
            $title = count($values) === 1;
            if ($title) {
                $merges[] = 'A'.($index + 1).':'.$this->column($width).($index + 1);
            }
            $header = count($values) > 1 && !in_array('', $values, true);
            if ($header) $headingRow = $index + 1;
            $formatted[] = ['values' => $values, 'style' => $title ? 1 : ($header ? 11 : 4), 'height' => $title ? 28 : 22];
        }
        $sheet = ['monitoring' => true, 'rows' => $formatted, 'merges' => $merges,
            'headings' => array_fill(0, $width, ''), 'repeatRows' => '!$'.$headingRow.':$'.$headingRow];
        return $this->workbookBytes(['Population report' => $sheet], []);
    }

    private function workbookBytes(array $sheets, array $report): string
    {
        // Keep exports independent of the web server's system temporary directory.
        $directory = storage_path('framework/cache');
        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new RuntimeException('The application cache directory is not writable.');
        }
        $path = $directory.DIRECTORY_SEPARATOR.'population-xlsx-'.bin2hex(random_bytes(16)).'.tmp';

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not open the population spreadsheet.');
            }
            try {
                $zip->addFromString('[Content_Types].xml', $this->contentTypes(count($sheets)));
                $zip->addFromString('_rels/.rels', $this->xml('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'));
                $zip->addFromString('xl/workbook.xml', $this->workbook($sheets));
                $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelationships(count($sheets)));
                $zip->addFromString('xl/styles.xml', $this->styles());
                foreach (array_values($sheets) as $index => $sheet) {
                    $zip->addFromString('xl/worksheets/sheet'.($index + 1).'.xml', $this->sheet($sheet, $report));
                }
            } finally {
                $zip->close();
            }

            foreach (array_values($sheets) as $index => $sheet) {
                if (empty($sheet['pictures'])) continue;
                if ($zip->open($path) !== true) throw new RuntimeException('Could not add signature images.');
                try {
                    $part = 'xl/worksheets/sheet'.($index+1).'.xml';
                    $xml = new \DOMDocument();
                    $xml->loadXML($zip->getFromName($part), LIBXML_NONET);
                    WorksheetSignatures::add($zip, $part, $xml, $sheet['pictures']);
                    $zip->addFromString($part, $xml->saveXML());
                } finally {
                    $zip->close();
                }
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException('Could not read the population spreadsheet.');
            }

            return $contents;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function sheets(array $report, string $section, string $title): array
    {
        if ($section === 'summary' && ($report['historical'] ?? false)) {
            return ['Summary'=>$this->monitoringWorksheet($report)];
        }
        $summary = [
            'Summary' => ['title' => 'Population, families and households', 'headings' => ['Indicator', 'Count'], 'rows' => [
                ['Total registered residents', $report['totalRecords']],
                ['Families', $report['totalFamilies'] ?: 'Not yet identified'],
                ['Households', $report['totalHouseholds'] ?: 'Not yet encoded'],
                ['Senior citizens', $report['totalSeniors']],
                ['Persons with disability', $report['totalPwd']],
            ]],
            'By Sex' => ['title' => 'Population by sex', 'headings' => ['Category', 'Residents'],
                'rows' => [...collect($report['sex'])->map(fn ($count, $label) => [$label, $count])->values()->all(), ['Total', $report['totalRecords']]]],
            'By Age' => ['title' => 'Population by age', 'headings' => ['Age group (years)', 'Residents'],
                'rows' => [...collect($report['ages'])->map(fn ($count, $label) => [$label, $count])->values()->all(), ['Total', $report['totalRecords']]]],
            'By Barangay' => ['title' => 'Summary by barangay',
                'headings' => ['Barangay', 'Residents', 'Male', 'Female', 'Families', 'Households', 'SC', 'PWD'],
                'rows' => $report['coverage']->map(fn ($area) => $area['records'] === 0
                    ? [$area['name'], 'Not yet encoded', '', '', '', '', '', '']
                    : [$area['name'], $area['records'], $area['sex']['Male'], $area['sex']['Female'], $area['families'], $area['households'], $area['seniors'], $area['pwd']])->values()->push([
                        'Total recorded', $report['totalRecords'], $report['sex']['Male'], $report['sex']['Female'],
                        $report['totalFamilies'], $report['totalHouseholds'], $report['totalSeniors'], $report['totalPwd'],
                    ])->all()],
            'Age by Barangay' => ['title' => 'Age groups by barangay',
                'headings' => array_merge(['Barangay'], array_map(fn ($label) => $label === 'Unknown / invalid birth date' ? 'Age unknown' : $label, array_keys($report['ages'])), ['Sex unspecified']),
                'rows' => $report['coverage']->map(fn ($area) => $area['records'] === 0
                    ? array_pad([$area['name'], 'Not yet encoded'], count($report['ages']) + 2, '')
                    : array_merge([$area['name']], array_values($area['ages']), [$area['sex']['Not specified / other']]))
                    ->values()->push(array_merge(['Total recorded'], array_values($report['ages']), [$report['sex']['Not specified / other']]))->all()],
        ];

        if ($section === 'summary') {
            $summary['Summary']=$this->monitoringWorksheet($report);
            return $report['totalBarangays'] > 1 ? $summary : array_slice($summary, 0, 3, true);
        }

        $key = ['sex' => 'By Sex', 'ages' => 'By Age', 'coverage' => 'By Barangay', 'area-ages' => 'Age by Barangay'][$section] ?? null;
        if ($key !== null) {
            if ($report['totalBarangays'] > 1 && $section === 'sex') {
                return ['By Sex' => $summary['By Sex'], 'By Barangay' => $summary['By Barangay']];
            }
            if ($report['totalBarangays'] > 1 && $section === 'ages') {
                return ['By Age' => $summary['By Age'], 'Age by Barangay' => $summary['Age by Barangay']];
            }

            return [$key => $summary[$key]];
        }

        $grouped = in_array($section, ['families', 'households'], true);
        $rows = [];
        $groupRows = [];
        $lastBarangay = null;
        foreach ($report['detailGroups'] as $group) {
            if ($report['totalBarangays'] > 1 && $group['barangay'] !== $lastBarangay) {
                $groupRows[] = count($rows);
                $rows[] = array_pad(['Barangay '.$group['barangay']], $grouped ? 6 : 5, '');
                $lastBarangay = $group['barangay'];
            }
            foreach ($group['members'] as $member) {
                $rows[] = [$member['barangay'], ...($grouped ? [$group['title']] : []), $member['name'] ?: 'Name not encoded',
                    $member['age'] ?? 'Unknown', $member['household'] ?: 'Not encoded', $member['birth_date'] ?? 'Not encoded'];
            }
            if ($grouped && $group['members']->isEmpty()) {
                $rows[] = [$group['barangay'], $group['title'], 'Name not encoded', 'Unknown',
                    $group['household_number'] ?: 'Not encoded', 'Not encoded'];
            }
        }

        return [$title => ['title' => $title, 'headings' => ['Barangay', ...($grouped ? ['Group'] : []), 'Name', 'Age', 'Household number', 'Birthdate'], 'rows' => $rows, 'groupRows' => $groupRows]];
    }

    private function sheet(array $sheet, array $report): string
    {
        if(!empty($sheet['monitoring'])) return $this->monitoringXml($sheet);
        // Each visible field occupies one actual Excel column, so filters never overlap merged headings.
        $columnCount = count($sheet['headings']);
        $lastColumn = $this->column($columnCount);
        $lastRow = max(10, count($sheet['rows']) + 9);
        $widths = array_map(fn ($heading) => match ($heading) {
            'Name' => 46, 'Barangay' => 23, 'Group' => 25, 'Age' => 9,
            'Household number' => 20, 'Birthdate' => 22,
            'Indicator', 'Category', 'Age group (years)' => 62,
            default => $columnCount === 2 ? 38 : 18,
        }, $sheet['headings']);
        $barangay = str_starts_with($report['scopeLabel'], 'Barangay ') ? substr($report['scopeLabel'], 9) : 'All barangays';
        $rows = [$this->row(1, [$sheet['title']], 1, 30), $this->row(2, [], 0, 8)];
        $merges = ['A1:'.$lastColumn.'1'];
        foreach (['A. REGION: VIII', 'B. PROVINCE: SOUTHERN LEYTE', 'C. CITY/MUNICIPALITY: TOMAS OPPUS', 'D. BARANGAY: '.$barangay] as $index => $label) {
            $number = $index + 3;
            $rows[] = $this->row($number, [$label], 8, 22);
            $merges[] = 'A'.$number.':'.$lastColumn.$number;
        }
        $dateColumn = max(2, $columnCount - 1);
        $location = array_fill(0, $columnCount, '');
        $location[0] = 'E. HOUSEHOLD NO.:';
        $location[$dateColumn - 1] = 'DATE ACCOMPLISHED: '.$report['generatedAt']->format('m/d/Y');
        $rows[] = $this->row(7, $location, 8, 30);
        if ($dateColumn > 2) {
            $merges[] = 'A7:'.$this->column($dateColumn - 1).'7';
        }
        if ($dateColumn < $columnCount) {
            $merges[] = $this->column($dateColumn).'7:'.$lastColumn.'7';
        }
        $rows[] = $this->row(8, [], 0, 8);
        $rows[] = $this->row(9, $sheet['headings'], 3, 32);
        foreach ($sheet['rows'] as $index => $values) {
            $group = in_array($index, $sheet['groupRows'] ?? [], true);
            $rows[] = $this->row($index + 10, $values, $group ? 6 : 4, $group ? 28 : $this->rowHeight($values, $widths));
            if ($group) {
                $merges[] = 'A'.($index + 10).':'.$lastColumn.($index + 10);
            }
        }
        if ($sheet['rows'] === []) {
            $rows[] = $this->row(10, ['No entries available in the selected scope.'], 4, 30);
            $merges[] = 'A10:'.$lastColumn.'10';
        }
        $mergeXml = implode('', array_map(fn ($range) => '<mergeCell ref="'.$range.'"/>', $merges));
        $columns = '';
        foreach ($widths as $index => $width) {
            $columns .= '<col min="'.($index + 1).'" max="'.($index + 1).'" width="'.$width.'" customWidth="1"/>';
        }
        // Section headings stay with their groups; flat lists can be filtered normally.
        $filter = empty($sheet['groupRows']) && $sheet['rows'] !== []
            ? '<autoFilter ref="A9:'.$lastColumn.$lastRow.'"/>' : '';

        return $this->xml('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            .'<dimension ref="A1:'.$lastColumn.$lastRow.'"/>'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0"><pane ySplit="9" topLeftCell="A10" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="26"/><cols>'.$columns.'</cols><sheetData>'.implode('', $rows).'</sheetData>'
            .$filter.'<mergeCells count="'.count($merges).'">'.$mergeXml.'</mergeCells>'
            .'<printOptions horizontalCentered="1"/><pageMargins left="0.3" right="0.3" top="0.4" bottom="0.4" header="0" footer="0"/>'
            .'<pageSetup orientation="landscape" paperSize="9" fitToWidth="1" fitToHeight="0"/>'
            .'</worksheet>');
    }

    private function monitoringWorksheet(array $report): array
    {
        $form=$report['monitoring'];$rows=[];$merges=[];$historical=$report['historical']??false;
        $add=function(array $values=[],int $style=0,int $height=16,bool $merge=false)use(&$rows,&$merges){
            $rows[]=['values'=>$values,'style'=>$style,'height'=>$height];
            if($merge) $merges[]='A'.count($rows).':E'.count($rows);
        };
        $add([$historical?'RBI FORM C - HISTORICAL TRANSCRIPTION':'RBI FORM C (Revised 2024)'],0,17,true);
        $add([],0,7);
        $add(['MONITORING REPORT'],1,23,true);
        $add(['for '.($form['semester']===1?'1st':'2nd').' Semester of CY '.$form['year']],7,18,true);
        $add([],0,10);
        $add(['REGION: VIII'],0,16,true);
        $add(['PROVINCE: SOUTHERN LEYTE'],0,16,true);
        $add(['CITY/MUNICIPALITY: TOMAS OPPUS'],0,16,true);
        $add(['BARANGAY: '.mb_strtoupper($form['barangay'])],0,16,true);
        $add(['Total No. of Barangay Inhabitants:',$report['totalRecords']],0,17);
        $add(['Total No. of Households:',$report['totalHouseholds']],0,17);
        $add(['Total No. of Families:',$historical?$report['totalFamilies']:($report['totalFamilies']?:($report['totalRecords']?'Not yet identified':'Not yet encoded'))],0,17);
        $add([],0,10);
        $headings=['INDICATORS','MALE','FEMALE','TOTAL','REMARKS'];
        $add($headings,11,20);
        $add(['Population by Age Bracket:'],12,17,true);
        foreach($form['ages'] as $row) $add([$row['label'],$row['male']??'-',$row['female']??'-',$row['total'],
            $row['remarks']??($row['unspecified']?'Sex unspecified: '.$row['unspecified']:'')],4,16);
        $add([$historical?'Sum of age brackets as recorded':'Total registered residents',$report['sex']['Male']??'-',$report['sex']['Female']??'-',$historical?$report['ageTotalSum']:$report['totalRecords'],
            $historical&&$report['ageTotalSum']!==$report['totalRecords']?'Differs from reported population':($report['sex']['Not specified / other']?'Sex unspecified: '.$report['sex']['Not specified / other']:'')],6,17);
        $add(['Population by Sector:'],12,17,true);
        foreach($form['sectors'] as $row) $add([$row['label'],$row['available']?$row['male']:'-',
            $row['available']?$row['female']:'-',$row['available']?$row['total']:'-',
            PopulationMonitoringReport::sectorRemarks($row)],4,19);
        $add([],0,9);
        $signatureRow=count($rows)+1;$add(['Prepared by:','','Submitted by:'],0,16);
        $merges[]='A'.$signatureRow.':B'.$signatureRow;$merges[]='C'.$signatureRow.':E'.$signatureRow;
        $add([],0,25);
        foreach([[$form['preparedBy']?:'________________________',$form['submittedBy']?:'________________________'],
            [$form['isBarangay']?'Barangay Secretary':'Authorized Municipal Preparer',$form['isBarangay']?'Punong Barangay':'Authorized Municipal Official'],
            ['(signature over printed name)','(signature over printed name)']] as [$left,$right]) {
            $n=count($rows)+1;$add([$left,'',$right],7,17);$merges[]='A'.$n.':B'.$n;$merges[]='C'.$n.':E'.$n;
        }
        $add([],0,7);
        $add(['Date Accomplished: '.($historical?'Not recorded on original':$report['generatedAt']->format('F d, Y'))],0,18,true);
        $add(['Note: Submit RBI Form C to DILG C/MLGOO as reference for encoding to BIS-BPS.'],8,22,true);
        if($historical){
            $add(['Digitized from preserved original. Counts and reporting period unchanged. Original signatures retained in the source; no current registry values applied.'],8,30,true);
            $add(['Blank or untranscribed cells are shown as a dash, not zero. Reported population: '.$report['totalRecords'].'; age-bracket sum: '.$report['ageTotalSum'].'.'],8,26,true);
        }else{
            $add(['Current registry as of '.$report['generatedAt']->format('d M Y').'; active registered residents matching Consolidated; transferred and inactive profiles excluded. Semester/year is a report label, not a reconstructed historical population.'],8,30,true);
            $add(['Ages use recorded birth dates. Sector counts use explicit tags only. A dash means not recorded; coverage is not verified complete.'],8,26,true);
        }
        $pictures = [];
        foreach (['prepared'=>'A','submitted'=>'C'] as $key=>$column) {
            if (!empty($report['signatures'][$key]['image'])) {
                $uri = SignatureImage::forReport($report['signatures'][$key]['image']);
                $pictures[$column.($signatureRow+2)] = base64_decode(substr($uri, 22));
            }
        }
        return ['monitoring'=>true,'headings'=>$headings,'rows'=>$rows,'merges'=>$merges,'pictures'=>$pictures];
    }

    private function monitoringXml(array $sheet): string
    {
        $rows='';foreach($sheet['rows'] as $index=>$row) $rows.=$this->row($index+1,$row['values'],$row['style'],$row['height']);
        $merges=implode('',array_map(fn($range)=>'<mergeCell ref="'.$range.'"/>',$sheet['merges']));
        return $this->xml('<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><dimension ref="A1:'.$this->column(count($sheet['headings'])).count($sheet['rows']).'"/>'
            .'<sheetViews><sheetView workbookViewId="0" showGridLines="0"/></sheetViews><sheetFormatPr defaultRowHeight="16"/>'
            .'<cols><col min="1" max="1" width="58" customWidth="1"/><col min="2" max="4" width="10" customWidth="1"/><col min="5" max="5" width="26" customWidth="1"/></cols>'
            .'<sheetData>'.$rows.'</sheetData><mergeCells count="'.count($sheet['merges']).'">'.$merges.'</mergeCells>'
            .'<printOptions horizontalCentered="1"/><pageMargins left="0.35" right="0.35" top="0.35" bottom="0.35" header="0" footer="0"/>'
            .'<pageSetup orientation="portrait" paperSize="9" fitToWidth="1" fitToHeight="1"/></worksheet>');
    }

    private function rowHeight(array $values, array $widths): int
    {
        $lines = 1;
        foreach (array_values($values) as $index => $value) {
            $capacity = max(1, (int) floor(($widths[$index] - 3) * 0.85));
            $wrapped = 0;
            foreach (preg_split('/\R/u', (string) $value) as $paragraph) {
                $wrapped += max(1, (int) ceil(mb_strwidth($paragraph, 'UTF-8') / $capacity));
            }
            $lines = max($lines, $wrapped);
        }

        return min(409, max(26, $lines * 16 + 10));
    }

    private function row(int $number, array $values, int $style, int $height): string
    {
        $cells = '';
        foreach (array_values($values) as $index => $value) {
            $reference = $this->column($index + 1).$number;
            $cells .= is_int($value)
                ? '<c r="'.$reference.'" s="5"><v>'.$value.'</v></c>'
                : '<c r="'.$reference.'" s="'.$style.'" t="inlineStr"><is><t>'.$this->escape((string) $value).'</t></is></c>';
        }

        return '<row r="'.$number.'" ht="'.$height.'" customHeight="1">'.$cells.'</row>';
    }

    private function contentTypes(int $count): string
    {
        $sheets = '';
        for ($index = 1; $index <= $count; $index++) {
            $sheets .= '<Override PartName="/xl/worksheets/sheet'.$index.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }

        return $this->xml('<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .$sheets.'</Types>');
    }

    private function workbook(array $sheets): string
    {
        $entries = '';
        $printNames = '';
        foreach (array_keys($sheets) as $index => $name) {
            $entries .= '<sheet name="'.$this->escape($name).'" sheetId="'.($index + 1).'" r:id="rId'.($index + 1).'"/>';
            $quotedName = $this->escape("'".str_replace("'", "''", $name)."'");
            $lastColumn = $this->column(count($sheets[$name]['headings']));
            $monitoring=!empty($sheets[$name]['monitoring']);
            $lastRow = $monitoring ? count($sheets[$name]['rows']) : max(10, count($sheets[$name]['rows']) + 9);
            $printNames .= '<definedName name="_xlnm.Print_Titles" localSheetId="'.$index.'">'.$quotedName.($sheets[$name]['repeatRows'] ?? ($monitoring?'!$14:$15':'!$9:$9')).'</definedName>'
                .'<definedName name="_xlnm.Print_Area" localSheetId="'.$index.'">'.$quotedName.'!$A$1:$'.$lastColumn.'$'.$lastRow.'</definedName>';
        }

        return $this->xml('<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$entries.'</sheets><definedNames>'.$printNames.'</definedNames></workbook>');
    }

    private function workbookRelationships(int $count): string
    {
        $entries = '';
        for ($index = 1; $index <= $count; $index++) {
            $entries .= '<Relationship Id="rId'.$index.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$index.'.xml"/>';
        }
        $entries .= '<Relationship Id="rId'.($count + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        return $this->xml('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$entries.'</Relationships>');
    }

    private function styles(): string
    {
        return $this->xml('<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="5"><font><sz val="11"/><name val="Times New Roman"/><color rgb="FF000000"/></font><font><b/><sz val="14"/><name val="Times New Roman"/><color rgb="FF000000"/></font><font><b/><sz val="11"/><name val="Times New Roman"/><color rgb="FF000000"/></font><font><sz val="11"/><name val="Times New Roman"/><color rgb="FF000000"/></font><font><sz val="11"/><name val="Times New Roman"/><color rgb="FF000000"/></font></fonts>'
            .'<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF1895CE"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE4EEF3"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FF000000"/></left><right style="thin"><color rgb="FF000000"/></right><top style="thin"><color rgb="FF000000"/></top><bottom style="thin"><color rgb="FF000000"/></bottom><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="13"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1" indent="1"/></xf>'
            .'<xf numFmtId="3" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="3" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFill="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
            .'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>');
    }

    private function column(int $number): string
    {
        $label = '';
        while ($number > 0) {
            $number--;
            $label = chr(65 + $number % 26).$label;
            $number = intdiv($number, 26);
        }

        return $label;
    }

    private function escape(string $value): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);

        return htmlspecialchars($clean ?? '', ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function xml(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.$body;
    }
}
