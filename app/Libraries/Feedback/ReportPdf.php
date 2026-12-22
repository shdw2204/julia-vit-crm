<?php

declare(strict_types=1);

namespace App\Libraries\Feedback;

/** Minimal, self-contained PDF writer for the fixed report block schema.
 *  Uses an embedded DejaVu Sans subset, CID glyph widths and an identity ToUnicode map.
 *  No browser, external network requests or server font installation required.
 */
final class ReportPdf
{
    private array $objects=[];
    private array $pages=[];
    private array $widths;
    private string $current='';
    private float $y=48;
    private const WIDTH=595;
    private const HEIGHT=842;
    private const MARGIN=44;
    private const BODY=507;

    public function render(array $blocks): string
    {
        $font=json_decode(file_get_contents(APPPATH.'ThirdParty/ReportFont/font.json'),true,flags:JSON_THROW_ON_ERROR);
        $this->widths=$font['widths'];
        $this->objects=[];
        $this->pages=[];
        $this->current='';
        $this->y=48;
        $catalog=$this->object('');
        $pageRoot=$this->object('');
        $fontFile=$this->object($this->stream(base64_decode($font['font'],true),'/Filter /FlateDecode /Length1 '.$font['length']));
        $map=$this->object($this->stream(base64_decode($font['mapping'],true),'/Filter /FlateDecode'));
        $descriptor=$this->object("<< /Type /FontDescriptor /FontName /DejaVuSans /Flags 32 /FontBBox [-1021 -463 1794 1232] /ItalicAngle 0 /Ascent 928 /Descent -236 /CapHeight 729 /StemV 80 /FontFile2 $fontFile 0 R >>");
        $widths='';
        foreach ($this->widths as $code=>$width) $widths.="$code [$width] ";
        $cid=$this->object("<< /Type /Font /Subtype /CIDFontType2 /BaseFont /DejaVuSans /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor $descriptor 0 R /DW 600 /W [$widths] /CIDToGIDMap $map 0 R >>");
        $unicode=$this->object($this->stream("/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /Identity-UCS def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n1 beginbfrange\n<0000> <FFFF> <0000>\nendbfrange\nendcmap\nCMapName currentdict /CMap defineresource pop\nend\nend"));
        $fontId=$this->object("<< /Type /Font /Subtype /Type0 /BaseFont /DejaVuSans /Encoding /Identity-H /DescendantFonts [$cid 0 R] /ToUnicode $unicode 0 R >>");
        foreach ($blocks as $index=>$block) {
            // Keep a compact metric summary and its explanatory note on the same page.
            if ($block['type']==='heading' && ($blocks[$index+1]['type']??null)==='metrics') {
                $height=40;
                foreach ($blocks[$index+1]['items'] as $label=>$value) {
                    $height+=16+17*count($this->wrap($label.': '.$value,12,self::BODY-20));
                }
                if (($blocks[$index+2]['type']??null)==='paragraph') {
                    $height+=18*count($this->wrap($blocks[$index+2]['text'],12,self::BODY))+4;
                }
                if ($height<=self::HEIGHT-92) $this->space($height);
            }
            if ($block['type']==='heading' && ($blocks[$index+1]['type']??null)==='chart') {
                $this->space(310);
            }
            switch ($block['type']) {
                case 'title': $this->paragraph($block['text'],18,true);break;
                case 'heading': $this->space(82);$this->y+=10;$this->paragraph($block['text'],15,true);break;
                case 'paragraph': $this->paragraph($block['text']);break;
                case 'progress':
                    $this->paragraph($block['text']);$this->space(14);
                    $this->rect(self::MARGIN,$this->y,self::BODY,7,'0.90 0.94 0.93');
                    $this->rect(self::MARGIN,$this->y,self::BODY*max(0,min(100,$block['value']))/100,7,'0.25 0.55 0.42');$this->y+=15;break;
                case 'metrics':
                    foreach ($block['items'] as $label=>$value) {
                        $lines=$this->wrap($label.': '.$value,12,self::BODY-20);
                        $height=16+17*count($lines);$this->space($height);
                        $this->rect(self::MARGIN,$this->y,self::BODY,$height-4,'0.92 0.96 0.94');
                        foreach ($lines as $i=>$line) $this->write($line,self::MARGIN+10,$this->y+15+17*$i,12);
                        $this->y+=$height;
                    }break;
                case 'table':
                    $this->table($block['headers'],$block['rows']);break;
                case 'chart':
                    $this->chart($block['chart']);break;
            }
        }
        $this->flush();
        $kids=[];
        foreach ($this->pages as $page) {
            $contents=$this->object($this->stream($page));
            $kids[]=$this->object("<< /Type /Page /Parent $pageRoot 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 $fontId 0 R >> >> /Contents $contents 0 R >>");
        }
        $references=implode(' ',array_map(fn($id)=>"$id 0 R",$kids));
        $this->objects[$pageRoot]="<< /Type /Pages /Count ".count($kids)." /Kids [$references] >>";
        $this->objects[$catalog]="<< /Type /Catalog /Pages $pageRoot 0 R >>";
        $pdf="%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";$offsets=[];
        foreach ($this->objects as $id=>$object) {
            $offsets[$id]=strlen($pdf);$pdf.="$id 0 obj\n$object\nendobj\n";
        }
        $xref=strlen($pdf);$size=count($this->objects)+1;
        $pdf.="xref\n0 $size\n0000000000 65535 f \n";
        foreach ($offsets as $offset) $pdf.=sprintf("%010d 00000 n \n",$offset);
        return $pdf."trailer\n<< /Size $size /Root $catalog 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    private function object(string $value): int
    {
        $id=count($this->objects)+1;$this->objects[$id]=$value;return $id;
    }
    private function stream(string $data,string $extra=''): string
    {
        return '<< /Length '.strlen($data).' '.$extra." >>\nstream\n".$data."\nendstream";
    }
    private function space(float $height): void
    {
        if ($this->y+$height>self::HEIGHT-44) $this->flush();
    }
    private function flush(): void
    {
        $this->rect(self::MARGIN,self::HEIGHT-35,self::BODY,1,'0.81 0.89 0.86');
        $this->write((string)(count($this->pages)+1),self::WIDTH/2,self::HEIGHT-20,9);
        $this->pages[]=$this->current;$this->current='';$this->y=48;
    }
    private function code(string $char): int
    {
        $cp=mb_ord($char,'UTF-8');
        return isset($this->widths[$cp])?$cp:63;
    }
    private function width(string $text,float $size): float
    {
        $w=0;foreach (mb_str_split($text) as $char) $w+=$this->widths[$this->code($char)];
        return $size*$w/1000;
    }
    private function write(string $text,float $x,float $top,float $size,bool $heading=false): void
    {
        $hex='';foreach(mb_str_split($text) as $char) $hex.=sprintf('%04X',$this->code($char));
        $color=$heading?'0.14 0.36 0.31':'0.13 0.19 0.24';
        $this->current.=sprintf("BT /F1 %.2F Tf %s rg 1 0 0 1 %.2F %.2F Tm <%s> Tj ET\n",$size,$color,$x,self::HEIGHT-$top,$hex);
    }
    private function wrap(string $text,float $size,float $width): array
    {
        $lines=[];
        foreach (preg_split('/\R/u',$text) as $paragraph) {
            $line='';
            foreach (preg_split('/\s+/u',trim($paragraph),-1,PREG_SPLIT_NO_EMPTY) as $word) {
                if ($line!=='' && $this->width($line.' '.$word,$size)<=$width) {$line.=' '.$word;continue;}
                if ($line!=='') {$lines[]=$line;$line='';}
                foreach (mb_str_split($word) as $char) {
                    if ($line!=='' && $this->width($line.$char,$size)>$width) {$lines[]=$line;$line='';}
                    $line.=$char;
                }
            }
            $lines[]=$line;
        }
        return $lines;
    }
    private function paragraph(string $text,float $size=12,bool $heading=false): void
    {
        foreach ($this->wrap($text,$size,self::BODY) as $line) {
            $this->space($size+7);$this->y+=$size;$this->write($line,self::MARGIN,$this->y,$size,$heading);$this->y+=6;
        }
        $this->y+=4;
    }
    private function rect(float $x,float $top,float $w,float $h,string $color): void
    {
        $this->current.=sprintf("%s rg %.2F %.2F %.2F %.2F re f\n",$color,$x,self::HEIGHT-$top-$h,$w,$h);
    }
    private function table(array $headers,array $rows): void
    {
        $columns=[112,117,127,151];
        $header=static fn($headers)=>array_map(fn($h)=>[$h],$headers);
        $this->space(58);
        $this->tableRow($header($headers),$columns,true);
        foreach ($rows as $row) {
            $cells=[];
            foreach ($row as $i=>$text) $cells[]=$this->wrap($text,11,$columns[$i]-14);
            $remaining=max(array_map('count',$cells));
            if ($remaining <= 44 && $this->y+12+15*$remaining > self::HEIGHT-44) {
                $this->flush();
                $this->tableRow($header($headers),$columns,true);
            }
            while ($remaining>0) {
                $capacity=(int)floor((self::HEIGHT-44-$this->y-12)/15);
                if ($capacity<1) {$this->flush();$this->tableRow($header($headers),$columns,true);continue;}
                $take=min($remaining,$capacity);
                $part=array_map(fn($cell)=>array_slice($cell,0,$take),$cells);
                $this->tableRow($part,$columns,false);
                $cells=array_map(fn($cell)=>array_slice($cell,$take),$cells);
                $remaining-=$take;
            }
        }
        $this->y+=10;
    }
    private function tableRow(array $cells,array $columns,bool $header): void
    {
        $height=12+15*max(array_map('count',$cells));$x=self::MARGIN;
        foreach ($cells as $i=>$lines) {
            $this->rect($x,$this->y,$columns[$i]-1,$height-1,$header?'0.86 0.93 0.89':'0.96 0.97 0.97');
            $this->current.=sprintf("0.77 0.84 0.82 RG 0.5 w %.2F %.2F %.2F %.2F re S\n",
                $x,self::HEIGHT-$this->y-$height,$columns[$i],$height);
            foreach ($lines as $j=>$line) $this->write($line,$x+7,$this->y+16+$j*15,11,$header);
            $x+=$columns[$i];
        }
        $this->y+=$height;
    }
    private function chart(array $chart): void
    {
        if (empty($chart['series'])) {$this->paragraph('Нет результатов для построения графика.');return;}
        if (!empty($chart['limited'])) $this->paragraph('Последние полные дни с результатами (до 5000 записей).');
        foreach ($chart['series'] as $series) {
            $this->space(235);
            $this->paragraph($series['scale'].' · максимум '.$series['maximum'],12,true);
            $top=$this->y;$bottom=$top+125;$left=self::MARGIN+40;$right=self::WIDTH-self::MARGIN;
            $points=$series['points'];$first=$points?strtotime($points[0]['date'].' UTC'):null;$last=$points?strtotime($points[count($points)-1]['date'].' UTC'):null;
            for ($i=0;$i<=4;$i++) {
                $y=$bottom-$i*31.25;
                $this->current.=sprintf("0.8 0.84 0.84 RG 0.4 w %.2F %.2F m %.2F %.2F l S\n",$left,self::HEIGHT-$y,$right,self::HEIGHT-$y);
                $this->write((string)round($series['maximum']*$i/4,2),self::MARGIN,$y+3,9);
            }
            foreach (['minimum'=>'0.77 0.48 0.13','desired'=>'0.26 0.44 0.75'] as $type=>$color) {
                $goal=$series['goals'][$type]??null;if ($goal===null) continue;
                $y=$bottom-125*$goal/$series['maximum'];
                $this->current.=sprintf("%s RG 1.2 w [6 4] 0 d %.2F %.2F m %.2F %.2F l S [] 0 d\n",$color,$left,self::HEIGHT-$y,$right,self::HEIGHT-$y);
            }
            $previous=null;
            foreach ($points as $point) {
                $x=$first===$last?($left+$right)/2:$left+($right-$left)*(strtotime($point['date'].' UTC')-$first)/($last-$first);
                $y=$bottom-125*$point['value']/$series['maximum'];
                if ($previous!==null) $this->current.=sprintf("0.23 0.50 0.43 RG 1.4 w %.2F %.2F m %.2F %.2F l S\n",$previous[0],self::HEIGHT-$previous[1],$x,self::HEIGHT-$y);
                $this->rect($x-2,$y-2,4,4,'0.23 0.50 0.43');$previous=[$x,$y];
            }
            if ($points) $this->write(gmdate('d.m.Y',$first),$left,$bottom+16,10);
            if ($first!==$last) $this->write(gmdate('d.m.Y',$last),$right-60,$bottom+16,10);
            $this->y=$bottom+24;$this->paragraph($points?'Фактические результаты':'Нет фактических результатов',10);
            foreach (['minimum'=>'Минимальная цель','desired'=>'Желаемая цель'] as $type=>$label) if (($series['goals'][$type]??null)!==null) $this->paragraph($label.': '.$series['goals'][$type],10);
        }
    }
}
