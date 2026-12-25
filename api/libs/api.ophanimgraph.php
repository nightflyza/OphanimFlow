<?php

/**
 * Performs charts data preprocessing and rendering
 */
class OphanimGraph {

    /**
     * Default graphs interval in seconds
     * 
     * @var int
     */
    protected $interval = 300;

    /**
     * Custom graphs palette
     * 
     * @var string
     */
    protected $palette = 'OphanimFlow';

    /**
     * Bandwidthd-like legacy custom palette overrides
     * 
     * @var array
     */
    protected $colorOverrides = array(
        1 => array('r' => 240, 'g' => 0, 'b' => 0),
        2 => array('r' => 140, 'g' => 0, 'b' => 0),
        3 => array('r' => 0, 'g' => 220, 'b' => 0),
        5 => array('r' => 252, 'g' => 93, 'b' => 0),
        6 => array('r' => 240, 'g' => 240, 'b' => 0),
        7 => array('r' => 174, 'g' => 174, 'b' => 174),
        8 => array('r' => 0, 'g' => 0, 'b' => 245),
        11 => array('r' => 54, 'g' => 49, 'b' => 22),
    );

    /**
     * Charts debug flag
     * 
     * @var bool
     */
    protected $debug = true;

    /**
     * Accurate charts instead of maximum performance flag
     *
     * @var bool
     */
    protected $accurateFlag = false;

    /**
     * Daily timeline allocation flag
     *
     * @var bool
     */
    protected $preallocTimelineFlag = false;

    //other predefined stuff
    const ROUTE_DUMPDATA = 'dumpdata';


    /**
                From the castle in the fog
                with countless battles

                              _,-'|
                           ,-'._  |
                 .||,      |####\ |
                \.`',/     \####| |
                = ,. =      |###| |
                / || \    ,-'\#/,'`.
                  ||     ,'   `,,. `.
                  ,|____,' , ,;' \| |
                 (3|\    _/|/'   _| |
                  ||/,-''  | >-'' _,\\
                  ||'      ==\ ,-'  ,'
                  ||       |  V \ ,|
                  ||       |    |` |
                  ||       |    |   \
                  ||       |    \    \
                  ||       |     |    \
                  ||       |      \_,-'
                  ||       |___,,--")_\
                  ||         |_|   ccc/
                  ||        ccc/
                  ||

                Surrounded with dull clouds and frozen winds
                I summon the mournful night

    */
    public function __construct() {
        global $ubillingConfig;
        $this->debug = $ubillingConfig->getAlterParam('CHARTS_DEBUG');
        $this->accurateFlag = $ubillingConfig->getAlterParam('CHARTS_ACCURATE');
        $this->preallocTimelineFlag = $ubillingConfig->getAlterParam('CHARTS_PREALLOC_TIMELINE');
    }

    /**
     * Converts byte counters into speed in Mbit/s for 5 mins
     *
     * @param int $bytes
     * @param bool $check
     * 
     * @return float
     */
    public function bytesToSpeed($bytes, $check = false) {
        $result = 0;
        if ($check) {
            if (!is_numeric($bytes)) {
                $bytes = trim($bytes);
            }
        }

        if ($bytes != 0) {
            $result = ($bytes * 8) / $this->interval / 1048576; //mbits per 5 minutes
        }

        return ($result);
    }

    /**
     * Converts byte counters into Mbytes
     *
     * @param int $bytes
     * 
     * @return float
     */
    public function bytesToMb($bytes) {
        $result = 0;
        if ($bytes != 0) {
            $result = $bytes / 1048576; //mbytes
        }
        return ($result);
    }

    /**
     * Returns raw chart data as array of filtered by date record lines
     *
     * @param string $ip
     * @param string $direction
     * @param string $dateFrom
     * @param string $dateTo
     * 
     * @return array
     */
    public function getChartData($ip, $direction, $dateFrom, $dateTo) {
        global $ubillingConfig;
        $result = array();
        $tsFrom = strtotime($dateFrom);
        $tsTo = strtotime($dateTo);
        $delimiter = OphanimClassifier::DELIMITER;
        $source = OphanimClassifier::DATA_PATH . $direction . '_' . $ip;

        if (file_exists($source)) {
            if ($ubillingConfig->getAlterParam('SPEED_LOAD')) {
                $depthEndTs = $tsTo;
                $nowTs = time();
                if ($nowTs > $depthEndTs) {
                    $depthEndTs = $nowTs;
                }
                $depthLimit = (($depthEndTs - $tsFrom) / $this->interval) + 200;
                $depthLimit = round($depthLimit);
                if ($depthLimit < 1) {
                    $depthLimit = 1;
                }
                $tailPath = $ubillingConfig->getAlterParam('TAIL_PATH');
                $command = $tailPath . ' -n ' . $depthLimit . ' ' . $source;
                $resultRaw = shell_exec($command);
                $resultRaw = explodeRows($resultRaw);
                if (!empty($resultRaw)) {
                    foreach ($resultRaw as $io => $eachLine) {
                        if (!empty($eachLine)) {
                            $eachLine = explode($delimiter, $eachLine);
                            if ($eachLine[0] >= $tsFrom and $eachLine[0] <= $tsTo) {
                                $result[] = $eachLine;
                            }
                        }
                    }
                }
            } else {
                $handle = fopen($source, 'r');
                while (!feof($handle)) {
                    $buffer = fgets($handle, 4096);
                    $buffer = trim($buffer);
                    if (!empty($buffer)) {
                        $eachLine = explode($delimiter, $buffer);
                        if ($eachLine[0] >= $tsFrom and $eachLine[0] <= $tsTo) {
                            $result[] = $eachLine;
                        }
                    }
                }
                fclose($handle);
            }
        }
        return ($result);
    }

    /**
     * Allocates timeline array with given intervals count
     * format array(hh:mm=>$zeroStruct) or array(d/m/Y hh:mm=>$zeroStruct) depends on start/end datetime
     *
     * @param string $dateFrom
     * @param string $dateTo
     * 
     * @return array
     */
    protected function preallocIntervalTimeline($dateFrom, $dateTo) {
        $result = array();
        $classifier = new OphanimClassifier();
        $classCount = sizeof($classifier->getBaseStruct());

        //zero filled array of speeds for each class
        $zeroStruct=array();
        for ($i = 0; $i < $classCount; $i++) {
            $zeroStruct[] = 0;
        }

        $tsFrom = strtotime($dateFrom);
        $tsTo = strtotime($dateTo);
        if ($tsFrom === false or $tsTo === false) {
            return ($result);
        }

        if ($tsFrom > $tsTo) {
            $tmpTs = $tsFrom;
            $tsFrom = $tsTo;
            $tsTo = $tmpTs;
        }

        $interval = $this->interval;
        if ($interval <= 0) {
            return ($result);
        }

        $startRemainder = $tsFrom % $interval;
        if ($startRemainder < 0) {
            $startRemainder += $interval;
        }
        $firstTick = $tsFrom - $startRemainder;
        if ($firstTick < 0) {
            $firstTick = 0;
        }

        $endRemainder = $tsTo % $interval;
        if ($endRemainder < 0) {
            $endRemainder += $interval;
        }
        $lastTick = ($endRemainder === 0) ? $tsTo : $tsTo + ($interval - $endRemainder);

        if ($firstTick > $lastTick) {
            return ($result);
        }

        $format = ($this->isMoreThanDay($dateFrom, $dateTo)) ?  "Y-m-d H:i" : "H:i";
        for ($currentTs = $firstTick; $currentTs <= $lastTick; $currentTs += $interval) {
            $result[date($format, $currentTs)] = $zeroStruct;
        }
        return ($result);
    }

    /**
     * Calculates if the timeline is more than one day to show full date in x-axis
     *
     * @param string $dateFrom
     * @param string $dateTo
     * 
     * @return int
     */
    protected function isMoreThanDay($dateFrom, $dateTo) {
        $result = false;
        $tsFrom = strtotime($dateFrom);
        $tsTo = strtotime($dateTo);
   
        if (($tsTo - $tsFrom) > 86400) {
            $result = true;
        }
        return ($result);   
    }

    /**
     * Returns number of intervals in one day
     *
     * @return int
     */
    protected function getDayIntervalCount() {
        $result = 86400 / $this->interval;
        return ($result);
    }

    /**
     * Parses raw traffic data per line and returns it prepared for charting as datetime=>speedsArr
     *
     * @param array $rawData
     * @param bool $allocTimeline
     * 
     * @return array
     */
    protected function parseSpeedData($rawData, $allocTimeline = false, $dateFrom = '', $dateTo = '') {
        $result = array();
        global $ubillingConfig;
        $validationFlag = $ubillingConfig->getAlterParam('VALIDATE_COUNTERS');
        $validationFlag = ($validationFlag) ? true : false;

        if ($allocTimeline) {
            $result = allocDayTimeline();
        }
        if (!empty($rawData)) {
            foreach ($rawData as $io => $eachLine) {
                $xAxis = ($this->isMoreThanDay($dateFrom, $dateTo)) ? date("Y-m-d H:i", $eachLine[0]) : date("H:i", $eachLine[0]);
                $tmpResult = array();
                foreach ($eachLine as $lnIdx => $lineData) {
                    if ($lnIdx > 0) {
                        $tmpResult[] = $this->bytesToSpeed($lineData, $validationFlag);
                    }
                }
                $result[$xAxis] = $tmpResult;
            }
        }
        return ($result);
    }


    /**
     * Renders PNG chart for some IP
     *
     * @param string $ip
     * @param string $direction
     * @param string $dateFrom
     * @param string $dateTo
     * @param string $width
     * @param string $height
     * @param string $titleAppend
     * 
     * @return void
     */
    public function renderGraph($ip, $direction, $dateFrom, $dateTo, $width = '', $height = '', $titleAppend = '') {
        $chartTitle = $ip;
        if ($direction == 'R') {
            $chartTitle = $ip . ' ' . __('Download');
        }
        if ($direction == 'S') {
            $chartTitle = $ip . ' ' . __('Upload');
        }
        if ($titleAppend) {
            $chartTitle .= $titleAppend;
        }

        $chartWidth = ($width) ? $width : 1540;
        $chartHeight = ($height) ? $height : 400;

        $chartMancer = new ChartMancer();
        $classifier = new OphanimClassifier();
        $legend = $classifier->getBaseStruct();

        $chartMancer->setImageWidth($chartWidth);
        $chartMancer->setImageHeight($chartHeight);

        $chartMancer->setPalette($this->palette);
        $chartMancer->setOverrideColors($this->colorOverrides);
        $chartMancer->setDebug($this->debug);
        $chartMancer->setChartLegend($legend);
        $chartMancer->setChartYaxisName(__('Mbit/s'));
        $chartMancer->setDisplayPeakValue(true);
        $chartMancer->setChartTitle($chartTitle);

        $chartDataRaw = $this->getChartData($ip, $direction, $dateFrom, $dateTo);
        $speedData = $this->parseSpeedData($chartDataRaw, false, $dateFrom, $dateTo);

        if (ubRouting::checkGet(self::ROUTE_DUMPDATA)) {
            print(wf_tag('pre', false));
            print('==== original data ===='.PHP_EOL);
            print('[stat] data keys count: '.sizeof($speedData).PHP_EOL);
            print_r($speedData);
         
        }

        if ($this->preallocTimelineFlag) {
            $preallocData = $this->preallocIntervalTimeline($dateFrom, $dateTo);
            //mixing preallocated empty timeline with actualspeed data
            $speedData = array_merge($preallocData, $speedData);
            ksort($speedData);
        }

        if (ubRouting::checkGet(self::ROUTE_DUMPDATA)) {
            print('==== mixed with timeline ===='.PHP_EOL);
            print('[stat] data keys count: '.sizeof($speedData).PHP_EOL);
            print_r($speedData);
            print(wf_tag('pre', true));
            die();
        }

        if (sizeof($speedData) > ($this->getDayIntervalCount())) {
            $chartMancer->setXLabelLen(10);
            $chartMancer->setXLabelsCount(12);
            $chartMancer->setCutSuffix('');
        } else {
            $chartMancer->setXLabelsCount(24);
            $chartMancer->setCutSuffix('');
        }

        $chartMancer->setDrawFirstColumn($this->accurateFlag);

        $chartMancer->renderChart($speedData);
    }
}
