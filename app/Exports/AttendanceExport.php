<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use App\Traits\AttendanceHelper; 
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Concerns\WithEvents;

class AttendanceExport implements FromCollection, WithHeadings, WithEvents, ShouldAutoSize
{
    /**
    * @return \Illuminate\Support\Collection
    */
    use AttendanceHelper;

    private $col_array;
    private $fixed_col_length;
    private $variable_col_length;
    private $mark_work_time_row_array;
    private $mark_work_time_col_array;
    private $mark_late_row_array;
    private $mark_late_col_array;
    private $variable_col_name_arr;
    private $arr_pos_weekend_holiday;
    private $cellRangeArr;
    private $markRedCellRangeArr;
    private $result;
    private $color_in_xls_status; 

    public function __construct($col_array,$fixed_col_length, $variable_col_length,$variable_col_name_arr,$mark_work_time_row_array,$mark_work_time_col_array,$mark_late_row_array,$mark_late_col_array, $arr_pos_weekend_holiday,$cellRangeArr, $markRedCellRangeArr,$result, $color_in_xls_status ) 
    {
       
        $this->col_array = $col_array??[];
        $this->fixed_col_length = $fixed_col_length??0;
        $this->variable_col_length = $variable_col_length??0;
        $this->variable_col_name_arr = $variable_col_name_arr??[];

        $this->mark_work_time_row_array = $mark_work_time_row_array;
        $this->mark_work_time_col_array = $mark_work_time_col_array;
        $this->mark_late_row_array = $mark_late_row_array;
        $this->mark_late_col_array = $mark_late_col_array;
        $this->arr_pos_weekend_holiday = $arr_pos_weekend_holiday;
        $this->cellRangeArr = $cellRangeArr;
        $this->markRedCellRangeArr = $markRedCellRangeArr;
        $this->result = $result;
        $this->color_in_xls_status = $color_in_xls_status;

    }

    public function collection()
    {
        return collect($this->result);
    }

    public function headings(): array
    {      
       return $this->col_array;
    }

    public function registerEvents(): array
    {
        set_time_limit(180);
    
        $cellRangeArr = $this->cellRangeArr ?? [];
        $markRedCellRangeArr = $this->markRedCellRangeArr ?? [];
        $color_in_xls_status = $this->color_in_xls_status ?? false;

        return [
            AfterSheet::class    => function(AfterSheet $event) use($cellRangeArr,$markRedCellRangeArr,$color_in_xls_status) {
                // $event->sheet->getStyle($cellRange)->applyFromArray([
                //     'borders' => [
                //         'allBorders' => [
                //             'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                //             'color' => ['argb' => str_pad(dechex(rand(0x000000, 0xFFFFFF)), 6, 0, STR_PAD_LEFT)],  //'000000'
                //         ],
                //     ],
                // ])->getAlignment()->setWrapText(true); 

                if( $color_in_xls_status)
                {
                    for($l=0;$l<count($cellRangeArr);$l++){

                        if($l==0){
                            $event->sheet->getDelegate()->getStyle($cellRangeArr[$l])
                            ->getFill()
                            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                            ->getStartColor()
                            ->setARGB('ffebbb');
                            
                        }
                        else if($l%2==0){
                            $event->sheet->getDelegate()->getStyle($cellRangeArr[$l])
                            ->getFill()
                            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                            ->getStartColor()
                            ->setARGB('e5f2ee');
                        }
                        else{
                            $event->sheet->getDelegate()->getStyle($cellRangeArr[$l])
                            ->getFill()
                            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                            ->getStartColor()
                            ->setARGB('f7a502');
                        }
                       
                    }
    
                    for($pos = 0;$pos<count($markRedCellRangeArr);$pos++){
    
                        $event->sheet->getDelegate()->getStyle($markRedCellRangeArr[$pos])
                        ->getFill()
                        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                        ->getStartColor()
                        ->setARGB('FF0000');
                    }
                }
                else{
                    
                }

              
                
               // $test = $event->sheet->getDelegate()->getStyle($cellRangeArr[0]);
               // dd($test);
                
            },
        ];


        
        //    return [
        //         AfterSheet::class    => function(AfterSheet $event)
        //         {
        //             $event->getSheet()->getDelegate()->getStyle('A1:G1')->applyFromArray(
        //                 array(
        //                     'borders' => array(
        //                         'allborders' => array(
        //                             'style' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
        //                             'color' => array('rgb' => '000000')
        //                         )
        //                     )
        //                 )
        //             );
        //         }
        //     ];
        
    }
}
