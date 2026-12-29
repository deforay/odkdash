<?php

namespace Application\Service;

use DateTime;
use CpChart\Data;
use DateTimeZone;
use CpChart\Image;
use CpChart\Chart\Pie;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Pool;
use Application\Service\ApiLogger;
use Application\Service\GuzzleApiLogMiddleware;
use JsonMachine\Items;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Style\SymfonyStyle;
use App\Audit\AuditScore;
use Doctrine\DBAL\Connection;
use CpChart\Chart\Radar;
use App\Export\FacilityReport;
use App\Export\Workbook;
use Application\Session\Container;
use Application\Model\EventLogTable;
use Application\Service\CommonService;
use Application\Model\SpiFormVer3Table;
use Application\Model\SpiFormVer6Table;
use Application\Model\SpiRtFacilitiesTable;
use App\Import\SheetRows;
use App\Pdf\ReportPdf;
use App\View\ViewHelpers;
use App\View\ViewRenderer;

class OdkFormService
{
    public $sm = null;
    public $translator = null;

    public function __construct($sm)
    {
        $this->sm = $sm;
        $this->translator = $sm->get('translator');
    }

    /**
     * Build a Guzzle HandlerStack with the api_logs middleware pushed on,
     * tagged with $source so every outbound call from sync-central-v3 or
     * sync-central-v6 lands in the api_logs table for later inspection.
     */
    private function buildLoggingHandler(string $source): HandlerStack
    {
        $stack = HandlerStack::create();
        /** @var ApiLogger $apiLogger */
        $apiLogger = $this->sm->get('ApiLogger');
        $stack->push(new GuzzleApiLogMiddleware($apiLogger, $source));
        return $stack;
    }

    public function getPerformance($params)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getPerformance($params);
    }

    public function getPerformanceLast30Days($params)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getPerformanceLast30Days($params);
    }

    public function getPerformanceLast180Days($params = null)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getPerformanceLast180Days();
    }

    public function getAllSubmissions($sortOrder = 'DESC')
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getAllSubmissions($sortOrder);
    }
    //export all submissions
    public function exportAllSubmissions($params)
    {
        try {
            $queryContainer = new Container('query');
            $loginContainer = new Container('credo');
            $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
            $username = $loginContainer->login;
            $trackTable = new EventLogTable($dbConnection);
            $displayDate = "";
            if (isset($params['dateRange']) && ($params['dateRange'] != "")) {
                $dateRangeDate = explode(" - ", $params['dateRange']);
                $fromDate = '';
                $toDate = '';
                if (isset($dateRangeDate[0]) && trim($dateRangeDate[0]) != "") {
                    $fromDate = $dateRangeDate[0];
                }
                if (isset($dateRangeDate[1]) && trim($dateRangeDate[1]) != "") {
                    $toDate = $dateRangeDate[1];
                }
                $displayDate = $fromDate === $toDate ? "Date Range : " . $fromDate : "Date Range : " . $fromDate . " to " . $toDate;
            } else {
                $displayDate = "Date Range : ";
            }
            $auditRndNo = '';
            $levelData = '';
            $affiliation = '';
            $province = '';
            $scoreLevel = '';
            $testPoint = '';
            if (isset($params['auditRndNo']) && ($params['auditRndNo'] != "")) {
                $auditRndNo = "Audit Round No. : " . $params['auditRndNo'];
            } else {
                $auditRndNo = "Audit Round No. : ";
            }
            $levelData = isset($params['level']) && ($params['level'] != "") ? "Level : " . $params['level'] : "Level : ";
            if (isset($params['affiliation']) && ($params['affiliation'] != "")) {
                $affiliation = "Affiliation : " . $params['affiliation'];
            } else {
                $affiliation = "Affiliation : ";
            }
            if (isset($params['province']) && ($params['province'] != "")) {
                $province = "Province/District(s) : " . implode(',', $params['province']);
            } else {
                $province = "Province/District(s) : ";
            }
            if (isset($params['scoreLevel']) && ($params['scoreLevel'] != "")) {
                $scoreLevel = "Score Level : " . $params['scoreLevel'];
            } else {
                $scoreLevel = "Score Level : ";
            }
            if (isset($params['testPoint']) && ($params['testPoint'] != "")) {
                $testPoint = "Type of Testing Point : " . $params['testPoint'];
            } else {
                $testPoint = "Type of Testing Point : ";
            }

            $stored = $queryContainer->exportAllDataQuery;
            if (!is_array($stored)) {
                // The list this export reruns was not opened in this session.
                return "";
            }
            $rows = $this->sm->get(Connection::class)->iterateAssociative($stored['sql'], $stored['values']);
            $filename = 'SPI-RT-CHECKLIST-version-3-' . time() . '.xlsx';
            $book = new Workbook(CommonService::downloadFile($filename), ['A1:Q1']);
            $book->addRow(['Facility Report SPI-RT--CHECKLIST-version-3']);
            $book->addRow([$displayDate, $auditRndNo, $levelData, $affiliation, $province, $scoreLevel, $testPoint]);
            $written = $this->writeAuditRows($book, $rows);
            $book->addRow(['No.of Audit(s)    : ' . $written['count']]);
            $book->addRow(['Avg. Audit Score    : ' . ($written['count'] > 0 ? round($written['auditScore'] / $written['count'], 2) : '')]);
            foreach (self::SCORE_LEVEL_LABELS as $level => $label) {
                $book->addRow([$label . ($written['count'] > 0 ? $written['levels'][$level] : '')]);
            }
            $book->close();
            $subject = '';
            $eventType = 'Export-All Data';
            $action = "$username has exported all data SPI RT Checklist version 3";
            $resourceName = 'Export-All-Data-SPI-RT-v3';
            $trackTable->addEventLog($subject, $eventType, $action, $resourceName);
            return $filename;
        } catch (\Exception $exc) {
            error_log("SPI-RT--CHECKLIST-version-3-REPORT-EXCEL--" . $exc->getMessage());
            error_log($exc->getTraceAsString());

            return "";
        }
    }

    public function getAllSubmissionsDetails($params)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        $acl = $this->sm->get('AppAcl');
        return $db->fetchAllSubmissionsDetails($params, $acl);
    }

    public function getAllDuplicateSubmissionsDetails()
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchAllDuplicateSubmissionsDetails();
    }

    public function getAllSubmissionsDatas($params)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        $acl = $this->sm->get('AppAcl');
        return $db->fetchAllSubmissionsDatas($params, $acl);
    }
    //get pending facility names
    public function getPendingFacilityNames()
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchPendingFacilityNames();
    }
    //get all facility names
    public function getAllFacilityNames()
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchAllFacilityNames();
    }
    //merge all facility name
    public function mergeFacilityName($params)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->mergeFacilityName($params);
    }

    public function getAuditRoundWiseData($params)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getAuditRoundWiseData($params);
    }

    public function getFormData($id, $pdf = 'no')
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        if (!$db->auditInScope($id)) {
            return false;
        }
        return $db->getFormData($id, $pdf);
    }

    public function getSpiV3FormLabels()
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormLabelsTable');
        return $db->getAllLabels();
    }

    public function approveFormStatus($params)
    {
        //\Zend\Debug\Debug::dump(count($params['idList']));die;
        $connection = $this->sm->get(Connection::class);
        $connection->beginTransaction();
        try {
            $facilityDb = $this->sm->get('SpiRtFacilitiesTable');
            $db = $this->sm->get('SpiFormVer3Table');
            $result = 0;
            if (isset($params['idList']) && $params['idList'] != '') {
                $counter = count($params['idList']);
                for ($i = 0; $i < $counter; $i++) {
                    if (!$db->auditInScope($params['idList'][$i])) {
                        continue;
                    }
                    $result = $db->updateFormStatus($params['idList'][$i], 'approved');
                    $facilityDb->addFacilityBasedOnForm($params['idList'][$i]);
                }
            }
            if (isset($params['id']) && $db->auditInScope($params['id'])) {
                $result = $db->updateFormStatus($params['id'], 'approved');
                $facilityDb->addFacilityBasedOnForm($params['id']);
            }
            if ($result > 0) {
                $connection->commit();
                return $result;
            }
            // Nothing was approved, so nothing done here should stand.
            $connection->rollBack();
        } catch (\Exception $exc) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function getAllApprovedSubmissions($sortOrder = 'DESC')
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchAllApprovedSubmissions($sortOrder);
    }

    public function getAllApprovedSubmissionsTable($params)
    {
        /** @var SpiFormVer3Table  $db */
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fecthAllApprovedSubmissionsTable($params);
    }
    //export facilty report
    public function exportFacilityReport($params)
    {
        try {
            $queryContainer = new Container('query');
            $loginContainer = new Container('credo');
            $userName = $loginContainer->login;
            $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
            $trackTable = new EventLogTable($dbConnection);
            $filename = 'facility-report-v3' . date('d-M-Y-H-i-s') . '.xlsx';
            if (isset($params['dateRange']) && ($params['dateRange'] != "")) {
                $dateRangeDate = explode(" - ", $params['dateRange']);
                $fromDate = '';
                $toDate = '';
                if (isset($dateRangeDate[0]) && trim($dateRangeDate[0]) != "") {
                    $fromDate = $dateRangeDate[0];
                }
                if (isset($dateRangeDate[1]) && trim($dateRangeDate[1]) != "") {
                    $toDate = $dateRangeDate[1];
                }
                $displayDate = $fromDate === $toDate ? "Date : " . $fromDate : "Date : " . $fromDate . " to " . $toDate;
            } else {
                $displayDate = "";
            }

            $stored = $queryContainer->exportQuery;
            if (!is_array($stored)) {
                // The list this export reruns was not opened in this session.
                return "";
            }
            $rows = (function () use ($stored): \Generator {
                foreach ($this->sm->get(Connection::class)->iterateAssociative($stored['sql'], $stored['values']) as $aRow) {
                    yield [
                        $aRow['facilityname'],
                        trim((string) ($aRow['assesmentofaudit'] ?? '')) != '' ? CommonService::humanReadableDateFormat($aRow['assesmentofaudit']) : '',
                        $aRow['testingpointname'] . ' - ' . $aRow['testingpointtype'],
                        $aRow['PERSONAL_SCORE'],
                        $aRow['PHYSICAL_SCORE'],
                        $aRow['SAFETY_SCORE'],
                        $aRow['PRETEST_SCORE'],
                        $aRow['TEST_SCORE'],
                        $aRow['POST_SCORE'],
                        $aRow['EQA_SCORE'],
                        $aRow['FINAL_AUDIT_SCORE'],
                        round((float) ($aRow['AUDIT_SCORE_PERCANTAGE'] ?? $aRow['AUDIT_SCORE_PERCENTAGE']), 2),
                    ];
                }
            })();
            FacilityReport::write(CommonService::downloadFile($filename), 'Facility Report Version 3', $displayDate, ['Facility name', 'Audit Date', 'Testing Point', 'Personnel Training & Certification', 'Physical', 'Safety', 'Pre-Testing', 'Testing', 'Post-Testing', 'External QA', 'Total', '% Scores'], $rows);
            $subject = '';
            $eventType = 'Export-Facility';
            $action = $userName . ' has exported V3 Facility Report';
            $resourceName = 'Export-SPI-RT Version 3 Facility Report';
            $trackTable->addEventLog($subject, $eventType, $action, $resourceName);
            return $filename;
        } catch (\Exception $exc) {
            error_log("GENERATE-FACILITY-REPORT-EXCEL--" . $exc->getMessage());
            error_log($exc->getTraceAsString());
            return "";
        }
    }

    public function getAllApprovedSubmissionLocation($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchAllApprovedSubmissionLocation($params);
    }

    public function getZeroQuestionCounts($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getZeroQuestionCounts($params);
    }

    public function getAllApprovedTestingVolume($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getAllApprovedTestingVolume($params);
    }

    public function getSpiV3PendingCount()
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->getSpiV3PendingCount();
    }

    public function updateSpiForm($params)
    {
        $connection = $this->sm->get(Connection::class);
        $connection->beginTransaction();
        try {
            $db = $this->sm->get('SpiFormVer3Table');
            if (!$db->auditInScope(base64_decode((string) ($params['formId'] ?? '')))) {
                $connection->rollBack();
                return 0;
            }
            $result = $db->updateSpiFormDetails($params);
            if ($result > 0) {
                $connection->commit();
                $container = new Container('alert');
                $container->alertMsg = 'Form details updated successfully';
                return $result;
            }
        } catch (\Exception $exc) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    //get all audit round no
    public function getSpiV3FormAuditNo()
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchSpiV3FormAuditNo();
    }

    public function getFacilitiesAudits($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchFacilitiesAudits($params);
    }

    public function deleteAuditData($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        if (!$db->auditInScope($params['deleteId'] ?? null)) {
            return 0;
        }
        return $db->deleteAuditRowData($params);
    }

    public function getSpiV3FormFacilityAuditNo($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchSpiV3FormFacilityAuditNo($params);
    }

    public function getAllApprovedSubmissionsDetailsBasedOnAuditDate($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        $acl = $this->sm->get('AppAcl');
        return $db->fetchAllApprovedSubmissionsDetailsBasedOnAuditDate($params, $acl);
    }

    public function getAuditTokens(): array
    {
        return $this->sm->get('SpiFormVer6Table')->fetchAuditTokens();
    }

    public function getSpiV3FormUniqueTokens()
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchSpiV3FormUniqueTokens();
    }

    public function getViewDataDetails($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchViewDataDetails($params);
    }

    public function getAllTestingPointType()
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchAllTestingPointType();
    }

    public function getTestingPointTypeNamesByType($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchTestingPointTypeNamesByType($params);
    }

    public function getSpiV3FormUniqueLevelNames()
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchSpiV3FormUniqueLevelNames();
    }
    public function getSpiV3FormUniqueDistrict()
    {
        $db = $this->sm->get('SpiRtFacilitiesTable');
        return $db->getSpiV3FormUniqueDistrict();
    }
    public function getDistrictData($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->fetchDistrictData($params);
    }

    public function addDownloadData($params)
    {
        $db = $this->sm->get('SpiFormVer3DownloadTable');
        return $db->addDownloadDataDetails($params);
    }

    public function getDownloadDataList()
    {
        $db = $this->sm->get('SpiFormVer3DownloadTable');
        $result = $db->fetchDownloadDataList();
        if (!$result['downloadResult']) {
            return;
        }
        $requestId = (int) $result['downloadResult']['r_download_id'];
        $scope = $this->sm->get('UsersTable')->scopeOf((int) $result['downloadResult']['user']);
        $forms = $this->auditsInScope($result['formResult'], $scope, $this->sm->get('SpiFormVer3Table'));
        if (count($forms) > 0) {
            $folderPath = self::bulkDownloadFolder('v3-request-' . $requestId);
            $this->writeAuditPdfs($forms, 3, $folderPath);
            $zipFileName = 'SPI-RT-audits-bulk-download-' . $requestId . '-' . date('d-m-y-h-i-s') . ".zip";
            CommonService::zipFolder($folderPath, self::bulkDownloadFolder() . DIRECTORY_SEPARATOR . $zipFileName);
            // now we can remove the $folderPath
            CommonService::rmdirRecursive($folderPath);
            $db->setArchive($requestId, $zipFileName, implode(',', array_map('intval', array_column($forms, 'id'))));
        }
    }

    public function removeAudit($params)
    {
        if (!$this->sm->get('SpiFormVer3Table')->auditInScope($params['id'] ?? null)) {
            return false;
        }
        $db = $this->sm->get('SpiFormVer3DuplicateTable');
        return $db->removeAuditData($params);
    }

    /** Writes every V3 bulk download row to a file and returns its path. */
    public function getDownloadFilesRow(): string
    {
        $loginContainer = new Container('credo');
        $username = $loginContainer->login;
        $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
        $trackTable = new EventLogTable($dbConnection);
        $db = $this->sm->get('SpiFormVer3DownloadTable');
        $path = CommonService::downloadFile('SPI-RT-Audits-' . time() . '.xlsx');
        $book = new Workbook($path);
        $book->addRow(['Audit Round No', 'Audit Date', 'Testing Point Type', 'Testing Point Name', 'Level', 'Affiliation', 'Level Name', 'Audit Score']);
        $all = static fn($value) => trim((string) $value) == '' ? 'All' : $value;
        foreach ($db->fetchDownloadFilesRow() as $data) {
            $book->addRow([
                $all($data['auditroundno']),
                $data['assesmentofaudit'],
                $all($data['testingpointtype']),
                $all($data['testingpointname']),
                $all($data['level']),
                $all($data['affiliation']),
                $all($data['level_name']),
                $all($data['AUDIT_SCORE_PERCANTAGE']),
            ]);
        }
        $book->close();
        $trackTable->addEventLog('', 'Download-Audits', $username . ' has downloaded SPI RT Audits', 'Download-SPI-RT-Audits');
        return $path;
    }

    public function validateSPIV3File($params)
    {
        $db = $this->sm->get('SpiFormVer3TempTable');
        $dbMain = $this->sm->get('SpiFormVer3Table');
        $connection = $this->sm->get(Connection::class);
        $fileName = preg_replace('/[^A-Za-z0-9.]/', '-', $_FILES['fileName']['name']);
        $fileName = str_replace(" ", "-", $fileName);
        $ranNumber = str_pad(rand(0, pow(10, 6) - 1), 6, '0', STR_PAD_LEFT);
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $fileName = $ranNumber . "." . $extension;
        if (!in_array($extension, SheetRows::EXTENSIONS, true)) {
            return;
        }
        $importFolder = CommonService::privateUploadFolder('import-files');
        if (!file_exists($importFolder . DIRECTORY_SEPARATOR . $fileName) && move_uploaded_file($_FILES['fileName']['tmp_name'], $importFolder . DIRECTORY_SEPARATOR . $fileName)) {
            $db->deleteAll();
            $rows = SheetRows::read($importFolder . DIRECTORY_SEPARATOR . $fileName, $extension);
            // A heading such as "meta:instanceID" names the column instanceID.
            $headerName = [];
            foreach ($rows->current() ?? [] as $heading) {
                $header = explode(":", (string) $heading);
                $headerName[] = end($header);
            }
            $rows->next();
            $findInstancePosition = array_search('instanceID', $headerName);
            $findStartPosition = array_search('start', $headerName);
            $findEndPosition = array_search('end', $headerName);
            $findAuditSignPosition = array_search('auditorSignature', $headerName);
            $findAssesmentOfAuditPosition = array_search('assesmentofaudit', $headerName);
            for (; $rows->valid(); $rows->next()) {
                $cells = $rows->current();
                // A blank line stages nothing.
                if (array_filter($cells, static fn($cell) => $cell !== null) === []) {
                    continue;
                }
                $validateData = 0;
                foreach (array_keys($headerName) as $inc) {
                    $raw = $cells[$inc] ?? null;
                    $value = $raw;
                    if ($inc == $findStartPosition || $inc == $findEndPosition && trim($raw) != '') {
                        $dValue = explode(" ", trim($raw));
                        if (count($dValue) == 2) {
                            $value = trim($raw);
                        } else {
                            $originalDate = $dValue[5] . "-" . $dValue[1] . "-" . $dValue[2];
                            $newDate = date("Y-m-d", strtotime($originalDate));
                            $value = $newDate . "T" . $dValue[3] . ".000+02";
                        }
                    }
                    if ($inc == $findAssesmentOfAuditPosition) {
                        if (trim($raw) != '') {
                            $dValue = explode(" ", trim($raw));
                            if (count($dValue) == 2) {
                                $value = trim($raw);
                            } else {
                                $originalDate = $dValue[5] . "-" . $dValue[1] . "-" . $dValue[2];
                                $newDate = date("Y-m-d", strtotime($originalDate));
                                $value = $newDate;
                            }
                        } else {
                            $value = '0000:00:00';
                        }
                    } elseif ($inc == $findAuditSignPosition && trim($raw != '')) {
                        $auditorSign = array('url' => $raw);
                        $value = json_encode($auditorSign);
                    }
                    if ($inc == $findInstancePosition) {
                        $validateResult = $connection->fetchOne('SELECT 1 FROM spi_form_v_3 WHERE instanceID = ? LIMIT 1', [trim($raw)]);
                        if ($validateResult) {
                            $validateData = 1; //exist meta instance id
                        } else {
                            $validateData = 0; //new meta instance id
                        }
                    }
                    $spiv3FormData[$headerName[$inc]] = $value;
                }
                $spiv3FormData['spi_data_status'] = $validateData;
                $db->insert($spiv3FormData);
            }
        }
    }
    public function getAllValidateSpiv3Details($params)
    {
        $db = $this->sm->get('SpiFormVer3TempTable');
        return $db->fetchAllValidateSpiv3Details($params);
    }
    public function addValidateSpiv3Data($params)
    {
        $db = $this->sm->get('SpiFormVer3Table');
        return $db->addValidateSpiv3Data($params);
    }

    //version 6

    public function getAllSpiV6TestingPointType()
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchAllTestingPointTypeV6();
    }

    public function getAllSpiV6SubmissionsDetails($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        $acl = $this->sm->get('AppAcl');
        return $db->fetchAllSubmissionsDetails($params, $acl);
    }

    public function getAllV6DuplicateSubmissionsDetails()
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchAllV6DuplicateSubmissionsDetails();
    }

    /**
     * Writes the audits the V6 list last showed to a file and returns its
     * path, or null when this session has not opened the list.
     */
    public function getV6DownloadFilesRow(): ?string
    {
        $loginContainer = new Container('credo');
        $queryContainer = new Container('query');
        $username = $loginContainer->login;
        $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
        $trackTable = new EventLogTable($dbConnection);
        $stored = $queryContainer->exportAllDataQueryV6;
        if (!is_array($stored)) {
            return null;
        }
        $rows = $this->sm->get(Connection::class)->iterateAssociative($stored['sql'], $stored['values']);
        $path = CommonService::downloadFile('SPI-RRT-Audits-' . time() . '.xlsx');
        $book = new Workbook($path);
        $book->addRow(['Facility Name', 'Audit Round No', 'Audit Date', 'Testing Point Type', 'Level', 'Affiliation', 'Audit Score']);
        $all = static fn($value) => trim((string) $value) == '' ? 'All' : $value;
        foreach ($rows as $data) {
            $book->addRow([
                $data['facilityname'],
                $all($data['auditroundno']),
                CommonService::humanReadableDateFormat($data['assesmentofaudit']),
                $all($data['testingpointtype']),
                $all($data['level']),
                $all($data['affiliation']),
                $all($data['AUDIT_SCORE_PERCENTAGE']),
            ]);
        }
        $book->close();
        $trackTable->addEventLog('', 'Download-Audits', $username . ' has downloaded SPI RRT v6 Audits', 'Download-SPI-RRT-Audits');
        return $path;
    }

    public function removeAuditV6($params)
    {
        if (!$this->sm->get('SpiFormVer6Table')->auditInScope($params['id'] ?? null)) {
            return false;
        }
        $db = $this->sm->get('SpiFormVer6DuplicateTable');
        return $db->removeAuditData($params);
    }

    public function approveSpiV6FormStatus($params)
    {
        //\Zend\Debug\Debug::dump(count($params['idList']));die;
        $connection = $this->sm->get(Connection::class);
        $connection->beginTransaction();
        try {
            //$facilityDb = $this->sm->get('SpiRt5FacilitiesTable');
            $facilityDb = $this->sm->get('SpiRtFacilitiesTable');
            $db = $this->sm->get('SpiFormVer6Table');
            $result = 0;
            if (isset($params['idList']) && $params['idList'] != '') {
                $counter = count($params['idList']);
                for ($i = 0; $i < $counter; $i++) {
                    if (!$db->auditInScope($params['idList'][$i])) {
                        continue;
                    }
                    $result = $db->updateFormStatus($params['idList'][$i], 'approved');
                    $facilityDb->addFacilityBasedOnForm($params['idList'][$i], 6);
                }
            }
            if (isset($params['id']) && $db->auditInScope($params['id'])) {
                $result = $db->updateFormStatus($params['id'], 'approved');
                $facilityDb->addFacilityBasedOnForm($params['id'], 6);
            }
            if ($result > 0) {
                $connection->commit();
                return $result;
            }
            // Nothing was approved, so nothing done here should stand.
            $connection->rollBack();
        } catch (\Exception $exc) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function getSpiV6FormData($id, $pdf = 'no')
    {
        $db = $this->sm->get('SpiFormVer6Table');
        if (!$db->auditInScope($id)) {
            return false;
        }
        return $db->getFormData($id, $pdf);
    }

    public function exportSAndDV6Submissions($params)
    {
        try {
            $loginContainer = new Container('credo');
            $queryContainer = new Container('query');
            $username = $loginContainer->login;
            $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
            $trackTable = new EventLogTable($dbConnection);
            $displayDate = "";
            if (isset($params['dateRange']) && ($params['dateRange'] != "")) {
                $dateRangeDate = explode(" - ", $params['dateRange']);
                $fromDate = '';
                $toDate = '';
                if (isset($dateRangeDate[0]) && trim($dateRangeDate[0]) != "") {
                    $fromDate = $dateRangeDate[0];
                }
                if (isset($dateRangeDate[1]) && trim($dateRangeDate[1]) != "") {
                    $toDate = $dateRangeDate[1];
                }
                $displayDate = $fromDate === $toDate ? "Date Range : " . $fromDate : "Date Range : " . $fromDate . " to " . $toDate;
            } else {
                $displayDate = "Date Range : ";
            }
            $auditRndNo = '';
            $levelData = '';
            $affiliation = '';
            $scoreLevel = '';
            $testPoint = '';
            if (isset($params['auditRndNo']) && ($params['auditRndNo'] != "")) {
                $auditRndNo = "Audit Round No. : " . $params['auditRndNo'];
            } else {
                $auditRndNo = "Audit Round No. : ";
            }
            $levelData = isset($params['level']) && ($params['level'] != "") ? "Level : " . $params['level'] : "Level : ";
            if (isset($params['affiliation']) && ($params['affiliation'] != "")) {
                $affiliation = "Affiliation : " . $params['affiliation'];
            } else {
                $affiliation = "Affiliation : ";
            }
            if (isset($params['scoreLevel']) && ($params['scoreLevel'] != "")) {
                $scoreLevel = "Score Level : " . $params['scoreLevel'];
            } else {
                $scoreLevel = "Score Level : ";
            }
            if (isset($params['testPoint']) && ($params['testPoint'] != "")) {
                $testPoint = "Type of Testing Point : " . $params['testPoint'];
            } else {
                $testPoint = "Type of Testing Point : ";
            }

            $startDate = "";
            $endDate = "";
            if (isset($params['dateRange']) && ($params['dateRange'] != "")) {
                $dateField = explode(" ", $params['dateRange']);
                if (isset($dateField[0]) && trim($dateField[0]) != "") {
                    $startDate = CommonService::isoDateFormat($dateField[0]);
                }
                if (isset($dateField[2]) && trim($dateField[2]) != "") {
                    $endDate = CommonService::isoDateFormat($dateField[2]);
                }
            }

            $columns = ['formId', 'formVersion', 'meta-instance-id', 'meta-model-version', 'meta-ui-version', 'meta-submission-date', 'meta-is-complete', 'meta-date-marked-as-complete', 'start', 'end', 'today', 'deviceid', 'assesmentofaudit', 'auditEndTime', 'auditStartTime', 'auditroundno', 'facility', 'facilityname', 'testingpointtype', 'testingpointtype_other', 'physicaladdress', 'level', 'level_other', 'affiliation', 'affiliation_other', 'NumberofTester', 'AUDIT_SCORE_PERCENTAGE', 'AUDIT_SCORE_PERCENTAGE_ROUNDED', 'DO_SURVEILLANCE', 'S0_Q_1_SURVEILLANCE_STUDY_PROTOCOL_ELIGIBILITY', 'S0_C_1_SURVEILLANCE_STUDY_PROTOCOL_ELIGIBILITY', 'S0_Q_2_COUNSELORS_FOLLOWING_PROTOCOL', 'S0_C_2_COUNSELORS_FOLLOWING_PROTOCOL', 'S0_Q_3_TESTS_RECORDED_RECENCY', 'S0_C_3_TESTS_RECORDED_RECENCY', 'S0_Q_4_PROCESS_DOCUMENTED', 'S0_C_4_PROCESS_DOCUMENTED', 'S0_Q_5_RESULTS_RETURNED_IN_TWO_WEEKS', 'S0_C_5_RESULTS_RETURNED_IN_TWO_WEEKS', 'S0_Q_6_PROTOCOL_VIOLATION_DOCUMENTED', 'S0_C_6_PROTOCOL_VIOLATION_DOCUMENTED', 'S0_Q_7_DOCUMENTING_PROTOCOL_ERRORS', 'S0_C_7_DOCUMENTING_PROTOCOL_ERRORS', 'D0_N_1_DIAGNOSED_HIV_ABOVE_15', 'D0_D_1_DIAGNOSED_HIV_ABOVE_15', 'D0_S_1_DIAGNOSED_HIV_ABOVE_15', 'D0_N_2_CANDIDATE_SCREENED_FOR_PARTICIPATION', 'D0_D_2_CANDIDATE_SCREENED_FOR_PARTICIPATION', 'D0_S_2_CANDIDATE_SCREENED_FOR_PARTICIPATION', 'D0_N_3_ELIGIBLE_DURING_REVIEW_PERIOD', 'D0_D_3_ELIGIBLE_DURING_REVIEW_PERIOD', 'D0_S_3_ELIGIBLE_DURING_REVIEW_PERIOD', 'D0_N_4_ELIGIBLE_AND_DECLINED_REVIEW_PERIOD', 'D0_D_4_ELIGIBLE_AND_DECLINED_REVIEW_PERIOD', 'D0_S_4_ELIGIBLE_AND_DECLINED_REVIEW_PERIOD', 'D0_N_5_DOCUMENTED_AND_REFUSED', 'D0_D_5_DOCUMENTED_AND_REFUSED', 'D0_S_5_DOCUMENTED_AND_REFUSED', 'D0_N_6_PARTICIAPANTS_ENROLLED_IN_RTRI', 'D0_D_6_PARTICIAPANTS_ENROLLED_IN_RTRI', 'D0_S_6_PARTICIAPANTS_ENROLLED_IN_RTRI', 'D0_N_7_PARTICIAPANTS_INCORRECTLY_ENROLLED_IN_RTRI', 'D0_D_7_PARTICIAPANTS_INCORRECTLY_ENROLLED_IN_RTRI', 'D0_S_7_PARTICIAPANTS_INCORRECTLY_ENROLLED_IN_RTRI', 'D0_N_8_PARTICIAPANTS_CORRECTLY_ENROLLED_IN_RTRI', 'D0_D_8_PARTICIAPANTS_CORRECTLY_ENROLLED_IN_RTRI', 'D0_S_8_PARTICIAPANTS_CORRECTLY_ENROLLED_IN_RTRI'];
            $db = $this->sm->get(Connection::class);
            $where = ["spiv6.status != 'deleted'"];
            $values = [];
            if ($params['auditRndNo'] != '') {
                $where[] = 'spiv6.auditroundno = ?';
                $values[] = $params['auditRndNo'];
            }
            if (trim($startDate) != "" && trim($endDate) != "") {
                $where[] = 'spiv6.assesmentofaudit >= ? AND spiv6.assesmentofaudit <= ?';
                $values[] = $startDate;
                $values[] = $endDate;
            }
            // The testing point filter, as the V6 list applies it.
            if (isset($params['testPoint']) && trim($params['testPoint']) != '') {
                $where[] = 'spiv6.testingpointtype = ?';
                $values[] = $params['testPoint'];
                if (strtolower(trim($params['testPoint'])) == 'other' && trim($params['testPointName'] ?? '') != '') {
                    $where[] = 'spiv6.testingpointtype_other = ?';
                    $values[] = $params['testPointName'];
                }
            }
            if ($params['level'] != '') {
                $where[] = 'spiv6.level = ?';
                $values[] = $params['level'];
            }
            if ($params['affiliation'] != '') {
                $where[] = 'spiv6.affiliation = ?';
                $values[] = $params['affiliation'];
            }

            if (isset($params['scoreLevel']) && $params['scoreLevel'] != '') {
                if ($params['scoreLevel'] == 0) {
                    $where[] = "FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) < 40";
                } elseif ($params['scoreLevel'] == 1) {
                    $where[] = "FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) >= 40 AND FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) < 60";
                } elseif ($params['scoreLevel'] == 2) {
                    $where[] = "FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) >= 60 AND FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) < 80";
                } elseif ($params['scoreLevel'] == 3) {
                    $where[] = "FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) >= 80 AND FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) < 90";
                } elseif ($params['scoreLevel'] == 4) {
                    $where[] = "FLOOR(spiv6.AUDIT_SCORE_PERCENTAGE + 0.5) >= 90";
                }
            }
            if (!empty($loginContainer->token)) {
                $tokens = CommonService::inList($loginContainer->token);
                $where[] = 'spiv6.token IN (' . implode(', ', array_fill(0, count($tokens), '?')) . ')';
                array_push($values, ...$tokens);
            }
            $from = 'spi_form_v_6 AS spiv6';
            [$mapped, $mappedIds] = SpiRtFacilitiesTable::mappingCondition('fm');
            if ($mapped !== '') {
                $from .= ' LEFT JOIN spi_rt_3_facilities AS fm ON fm.id = spiv6.facility';
                $where[] = $mapped;
                array_push($values, ...$mappedIds);
            }
            $select = implode(', ', array_map(static fn(string $column): string => 'spiv6.' . $db->quoteSingleIdentifier($column), $columns));
            $rows = $db->iterateAssociative('SELECT ' . $select . ' FROM ' . $from . ' WHERE ' . implode(' AND ', $where), $values);
            $filename = 'SPI-RRT--CHECKLIST-version-6-S-AND-D-SECTION-' . time() . '.xlsx';
            $book = new Workbook(CommonService::downloadFile($filename), ['A1:Q1']);
            $book->addRow(['Facility Report SPI-RT--CHECKLIST-version-6-S-AND-D-SECTION']);
            $book->addRow([$displayDate, $auditRndNo, $levelData, $affiliation, $scoreLevel, $testPoint]);
            $written = $this->writeAuditRows($book, $rows);
            $book->addRow(['No.of Audit(s)    : ' . $written['count']]);
            $book->addRow(['Avg. Audit Score    : ' . ($written['count'] > 0 ? round($written['auditScore'] / $written['count'], 2) : '')]);
            foreach (self::SCORE_LEVEL_LABELS as $level => $label) {
                $book->addRow([$label . ($written['count'] > 0 ? $written['levels'][$level] : '')]);
            }
            $book->close();
            $subject = '';
            $eventType = 'Export-D and S Data';
            $action = $username . ' has exported D and S data SPI RRT v6';
            $resourceName = 'Export-D and S-Data-SPI-RRT-v6';
            $trackTable->addEventLog($subject, $eventType, $action, $resourceName);
            return $filename;
        } catch (\Exception $exc) {
            error_log("SPI-RT--CHECKLIST-version-6-S-AND-D-SECTION-REPORT-EXCEL--" . $exc->getMessage());
            error_log($exc->getTraceAsString());
            return "";
        }
    }

    public function exportAllV6Submissions($params)
    {
        try {
            $queryContainer = new Container('query');
            $loginContainer = new Container('credo');
            $username = $loginContainer->login;
            $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
            $trackTable = new EventLogTable($dbConnection);
            $displayDate = "";
            if (isset($params['dateRange']) && ($params['dateRange'] != "")) {
                $dateRangeDate = explode(" - ", $params['dateRange']);
                $fromDate = '';
                $toDate = '';
                if (isset($dateRangeDate[0]) && trim($dateRangeDate[0]) != "") {
                    $fromDate = $dateRangeDate[0];
                }
                if (isset($dateRangeDate[1]) && trim($dateRangeDate[1]) != "") {
                    $toDate = $dateRangeDate[1];
                }
                $displayDate = $fromDate === $toDate ? "Date Range : " . $fromDate : "Date Range : " . $fromDate . " to " . $toDate;
            } else {
                $displayDate = "Date Range : ";
            }
            $auditRndNo = '';
            $levelData = '';
            $affiliation = '';
            $scoreLevel = '';
            $testPoint = '';
            if (isset($params['auditRndNo']) && ($params['auditRndNo'] != "")) {
                $auditRndNo = "Audit Round No. : " . $params['auditRndNo'];
            } else {
                $auditRndNo = "Audit Round No. : ";
            }
            $levelData = isset($params['level']) && ($params['level'] != "") ? "Level : " . $params['level'] : "Level : ";
            if (isset($params['affiliation']) && ($params['affiliation'] != "")) {
                $affiliation = "Affiliation : " . $params['affiliation'];
            } else {
                $affiliation = "Affiliation : ";
            }
            if (isset($params['scoreLevel']) && ($params['scoreLevel'] != "")) {
                $scoreLevel = "Score Level : " . $params['scoreLevel'];
            } else {
                $scoreLevel = "Score Level : ";
            }
            if (isset($params['testPoint']) && ($params['testPoint'] != "")) {
                $testPoint = "Type of Testing Point : " . $params['testPoint'];
            } else {
                $testPoint = "Type of Testing Point : ";
            }
            $stored = $queryContainer->exportAllDataQueryV6;
            if (!is_array($stored)) {
                // The list this export reruns was not opened in this session.
                return "";
            }
            $rows = $this->sm->get(Connection::class)->iterateAssociative($stored['sql'], $stored['values']);
            $filename = 'SPI-RRT--CHECKLIST-version-6-' . time() . '.xlsx';
            $book = new Workbook(CommonService::downloadFile($filename), ['A1:Q1']);
            $book->addRow(['Facility Report SPI-RRT--CHECKLIST-version-6']);
            $book->addRow([$displayDate, $auditRndNo, $levelData, $affiliation, $scoreLevel, $testPoint]);
            $written = $this->writeAuditRows($book, $rows, self::V6_AVERAGED_COLUMNS);
            $book->addRow(['No.of Audit(s)    : ' . $written['count']]);
            $book->addRow(['Avg. Audit Score    : ' . ($written['count'] > 0 ? round(round($written['auditScore'] / $written['count'], 2)) : '')]);
            foreach (self::V6_AVERAGED_COLUMNS as $column) {
                $average = $written['count'] > 0 ? round($written['sums'][$column] / $written['count'], 2) : '';
                $book->addRow(['Avg. ' . $column . ' Score    : ' . $average]);
            }
            foreach (self::SCORE_LEVEL_LABELS as $level => $label) {
                $book->addRow([$label . ($written['count'] > 0 ? $written['levels'][$level] : '')]);
            }
            $book->close();
            $subject = '';
            $eventType = 'Export-All Data';
            $action = $username . ' has exported all data SPI RRT v6 ';
            $resourceName = 'Export-All-Data-SPI-RRT-v6';
            $trackTable->addEventLog($subject, $eventType, $action, $resourceName);
            return $filename;
        } catch (\Exception $exc) {
            error_log("SPI-RRT--CHECKLIST-version-6-REPORT-EXCEL--" . $exc->getMessage());
            error_log($exc->getTraceAsString());

            return "";
        }
    }

    /** Draws the chart in userFolder(). Returns its file name, or null if no audit matches the filters. */
    public function getSpiV6PerformancePieChart($params): ?string
    {
        $db = $this->sm->get('SpiFormVer6Table');
        $result = $db->getPerformanceV6($params);
        // echo "Prasath";die;
        $MyData = new Data();
        if (count($result) > 0) {
            foreach ($result as $key => $data) {
                $MyData->addPoints(array($data['level0'], $data['level1'], $data['level2'], $data['level3'], $data['level4']), "Level" . $key);
                $MyData->setSerieDescription("Level" . $key);
                $rgbColor = [];
                //Create a loop.
                foreach (array('r', 'g', 'b') as $color) {
                    //Generate a random number between 0 and 255.
                    $rgbColor[$color] = mt_rand(0, 255);
                }
                $MyData->setPalette("Level" . $key, array("R" => $rgbColor['r'], "G" => $rgbColor['g'], "B" => $rgbColor['b']));
            }
        }

        $percentage = $result[0]['level0'] + $result[0]['level1'] + $result[0]['level2'] + $result[0]['level3'] + $result[0]['level4'];
        if ($percentage == 0) {
            return null;
        }

        /* Define the absissa serie */
        $MyData->addPoints(
            array(
                $this->translator->translate('Level 0 (Below 40)') . "&nbsp;&nbsp;&nbsp;&nbsp;" . round(($result[0]['level0'] / $percentage) * 100, 1) . "%&nbsp;(" . $this->translator->translate('No. of Audits') . "&nbsp;" . $result[0]['level0'] . ")",
                $this->translator->translate('Level 1 (40-59)') . "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;" . round(($result[0]['level1'] / $percentage) * 100, 1) . "%&nbsp;(" . $this->translator->translate('No. of Audits') . "&nbsp;" . $result[0]['level1'] . ")",
                $this->translator->translate('Level 2 (60-79)') . "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;" . round(($result[0]['level2'] / $percentage) * 100, 1) . "%&nbsp;(" . $this->translator->translate('No. of Audits') . "&nbsp;" . $result[0]['level2'] . ")",
                $this->translator->translate('Level 3 (80-89)') . "&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;" . round(($result[0]['level3'] / $percentage) * 100, 1) . "%&nbsp;(" . $this->translator->translate('No. of Audits') . "&nbsp;" . $result[0]['level3'] . ")",
                $this->translator->translate('Level 4 (90 and above)') . "&nbsp;" . round(($result[0]['level4'] / $percentage) * 100, 1) . "%&nbsp;(" . $this->translator->translate('No. of Audits') . "&nbsp;" . $result[0]['level4'] . ")",
            ),
            "Labels"
        );
        $MyData->setAbscissa("Labels");

        /* Create the pChart object */
        $myPicture = new Image(400, 510, $MyData);
        $myPicture->drawRectangle(0, 0, 390, 480, array("R" => 0, "G" => 0, "B" => 0));
        $path = FONT_PATH . DIRECTORY_SEPARATOR;

        /* Set the default font properties */
        $myPicture->setFontProperties(array("FontName" => $path . "/Forgotte.ttf", "FontSize" => 13, "R" => 80, "G" => 80, "B" => 80));

        /* Enable shadow computing */
        $myPicture->setShadow(true, array("X" => 0, "Y" => 0, "R" => 0, "G" => 0, "B" => 0, "Alpha" => 0));

        $PieChart = new Pie($myPicture, $MyData);
        $PieChart->draw2DPie(195, 195, array("Radius" => 190, "Border" => true));
        $PieChart->drawPieLegend(5, 390);
        $fileName = 'piechart-spiv6.png';
        $myPicture->drawText(540, 200, "Extended AA pass / Splitted", ["R" => 0, "G" => 0, "B" => 0, "Align" => TEXT_ALIGN_TOPMIDDLE]);
        $fileName = 'piechart-spiv6.png';
        $PieChart->pChartObject->render(CommonService::userFolder() . DIRECTORY_SEPARATOR . $fileName);

        return $fileName;
    }

    public function getSpiV6AuditRoundWiseDataChart($params)
    {

        $db = $this->sm->get('SpiFormVer6Table');
        $result = $db->getAuditRoundWiseDataV6($params);
        $MyData = new Data();
        $filename = '';
        if (count($result) > 0) {
            foreach ($result as $auditNo => $adata) {
                //$MyData->addPoints(array(round($adata['PERSONAL_SCORE'],2),round($adata['PHYSICAL_SCORE'],2),round($adata['SAFETY_SCORE'],2),round($adata['PRETEST_SCORE'],2),round($adata['TEST_SCORE'],2),round($adata['POST_SCORE'],2),round($adata['EQA_SCORE'],2)),"Score".$auditNo);
                $MyData->addPoints(array(round($adata['PERSONAL_SCORE'], 2), round($adata['PHYSICAL_SCORE'], 2), round($adata['SAFETY_SCORE'], 2), round($adata['PRETEST_SCORE'], 2), round($adata['TEST_SCORE'], 2), round($adata['POST_SCORE'], 2), round($adata['EQA_SCORE'], 2), round($adata['RTRI_SCORE'], 2)), "Audit Performance");
                $MyData->setSerieDescription("Audit Performance" . $auditNo, $auditNo);
                $rgbColor = [];
                //Create a loop.
                foreach (array('r', 'g', 'b') as $color) {
                    //Generate a random number between 0 and 255.
                    $rgbColor[$color] = mt_rand(0, 255);
                }
                $MyData->setPalette("Audit Performance" . $auditNo, array("R" => $rgbColor['r'], "G" => $rgbColor['g'], "B" => $rgbColor['b']));
            }
        }
        /* Define the absissa serie */
        $MyData->addPoints(array("Personnel Training & Certification", "Physical", "Safety", "Pre-Testing", "Testing", "Post Testing Phase", "External Quality Audit", "RTRT Surveillance"), "Label");
        $MyData->setAbscissa("Label");

        /* Create the pChart object */
        $myPicture = new Image(600, 690, $MyData);
        //$myPicture->drawGradientArea(0,0,450,50,DIRECTION_VERTICAL,array("StartR"=>400,"StartG"=>400,"StartB"=>400,"EndR"=>480,"EndG"=>480,"EndB"=>480,"Alpha"=>0));
        //$myPicture->drawGradientArea(0,0,450,25,DIRECTION_HORIZONTAL,array("StartR"=>60,"StartG"=>60,"StartB"=>60,"EndR"=>200,"EndG"=>200,"EndB"=>200,"Alpha"=>0));
        //$myPicture->drawLine(0,25,450,25,array("R"=>255,"G"=>255,"B"=>255));
        //$RectangleSettings = array("R"=>180,"G"=>180,"B"=>180,"Alpha"=>50);

        /* Add a border to the picture */
        $myPicture->drawRectangle(0, 0, 599, 678, array("R" => 0, "G" => 0, "B" => 0));

        $path = FONT_PATH . DIRECTORY_SEPARATOR;
        /* Write the picture title */
        //$myPicture->setFontProperties(array("FontName"=>$path."/Silkscreen.ttf","FontSize"=>6));
        //$myPicture->drawText(10,13,"pRadar - Draw radar charts",array("R"=>255,"G"=>255,"B"=>255));

        /* Set the default font properties */
        $myPicture->setFontProperties(array("FontName" => $path . "/Forgotte.ttf", "FontSize" => 15, "R" => 80, "G" => 80, "B" => 80));
        /* Enable shadow computing */
        $myPicture->setShadow(true, array("X" => 1, "Y" => 1, "R" => 0, "G" => 0, "B" => 0, "Alpha" => 10));

        /* Create the pRadar object */
        $SplitChart = new Radar();
        /* Draw a radar chart */
        $myPicture->setGraphArea(15, 15, 590, 590);
        $Options = array("Layout" => RADAR_LAYOUT_STAR, "BackgroundGradient" => array("StartR" => 510, "StartG" => 510, "StartB" => 510, "StartAlpha" => 10, "EndR" => 414, "EndG" => 454, "EndB" => 250, "EndAlpha" => 10), "FontName" => $path . "/pf_arma_five.ttf", "FontSize" => 15);
        $SplitChart->drawRadar($myPicture, $MyData, $Options);

        /* Write the chart legend */
        $myPicture->setFontProperties(array("FontName" => $path . "/pf_arma_five.ttf", "FontSize" => 7));
        $myPicture->drawLegend(330, 620, array("Style" => LEGEND_BOX, "Mode" => LEGEND_VERTICAL));

        /* Render the picture (choose the best way) */
        $fileName = 'radar-spiv6.png';
        //print_r($fileName);die;
        $result = $myPicture->render(CommonService::userFolder() . DIRECTORY_SEPARATOR . $fileName);
        return $fileName;
    }

    public function getSpiV6AuditRoundWiseS0DataChart($params)
    {

        $db = $this->sm->get('SpiFormVer6Table');
        $result = $db->getAuditRoundWiseS0DataV6($params);
        $MyData = new Data();
        $filename = '';
        if (count($result) > 0) {
            foreach ($result as $auditNo => $adata) {
                //$MyData->addPoints(array(round($adata['PERSONAL_SCORE'],2),round($adata['PHYSICAL_SCORE'],2),round($adata['SAFETY_SCORE'],2),round($adata['PRETEST_SCORE'],2),round($adata['TEST_SCORE'],2),round($adata['POST_SCORE'],2),round($adata['EQA_SCORE'],2)),"Score".$auditNo);
                $MyData->addPoints(array(round($adata['SURVEILLANCE_STUDY_PROTOCOL_ELIGIBILITY'], 2), round($adata['COUNSELORS_FOLLOWING_PROTOCOL'], 2), round($adata['TESTS_RECORDED_RECENCY'], 2), round($adata['PROCESS_DOCUMENTED'], 2), round($adata['RESULTS_RETURNED_IN_TWO_WEEKS'], 2), round($adata['PROTOCOL_VIOLATION_DOCUMENTED'], 2), round($adata['DOCUMENTING_PROTOCOL_ERRORS'], 2)), "Audit Performance");
                $MyData->setSerieDescription("Audit Performance " . $auditNo, $auditNo);
                $rgbColor = [];
                //Create a loop., round($adata['RTRI_SCORE'], , round($adata['RTRI_SCORE'], 2)2)
                foreach (array('r', 'g', 'b') as $color) {
                    //Generate a random number between 0 and 255.
                    $rgbColor[$color] = mt_rand(0, 255);
                }
                $MyData->setPalette("Audit Performance" . $auditNo, array("R" => $rgbColor['r'], "G" => $rgbColor['g'], "B" => $rgbColor['b']));
            }
        }
        /* Define the absissa serie */
        $MyData->addPoints(array(
            "Surveilance Eligibility",
            "Counselor Protocol",
            "Recency Test Recorded",
            "Process Documented",
            "2 weeks Results",
            "Violation Documented",
            "Documented Errors",
        ), "Label");
        $MyData->setAbscissa("Label");

        /* Create the pChart object */
        $myPicture = new Image(600, 690, $MyData);

        /* Add a border to the picture */
        $myPicture->drawRectangle(0, 0, 599, 678, array("R" => 0, "G" => 0, "B" => 0));

        $path = FONT_PATH . DIRECTORY_SEPARATOR;
        /* Write the picture title */

        /* Set the default font properties */
        $myPicture->setFontProperties(array("FontName" => $path . "/Forgotte.ttf", "FontSize" => 15, "R" => 80, "G" => 80, "B" => 80));
        /* Enable shadow computing */
        $myPicture->setShadow(true, array("X" => 1, "Y" => 1, "R" => 0, "G" => 0, "B" => 0, "Alpha" => 10));

        /* Create the pRadar object */
        $SplitChart = new Radar();
        /* Draw a radar chart */
        $myPicture->setGraphArea(15, 15, 590, 590);
        $Options = array("Layout" => RADAR_LAYOUT_STAR, "BackgroundGradient" => array("StartR" => 510, "StartG" => 510, "StartB" => 510, "StartAlpha" => 10, "EndR" => 414, "EndG" => 454, "EndB" => 250, "EndAlpha" => 10), "FontName" => $path . "/pf_arma_five.ttf", "FontSize" => 15);
        $SplitChart->drawRadar($myPicture, $MyData, $Options);

        /* Write the chart legend */
        $myPicture->setFontProperties(array("FontName" => $path . "/pf_arma_five.ttf", "FontSize" => 7));
        $myPicture->drawLegend(330, 620, array("Style" => LEGEND_BOX, "Mode" => LEGEND_VERTICAL));

        /* Render the picture (choose the best way) */
        $fileName = 'radar-section-s0-spiv6.png';
        //print_r($fileName);die;
        $result = $myPicture->render(CommonService::userFolder() . DIRECTORY_SEPARATOR . $fileName);
        return $fileName;
    }

    public function getSpiV6AuditRoundWiseD0DataChart($params)
    {

        $db = $this->sm->get('SpiFormVer6Table');
        $result = $db->getAuditRoundWiseD0DataV6($params);
        $MyData = new Data();
        $filename = '';
        if (count($result) > 0) {
            foreach ($result as $auditNo => $adata) {
                //$MyData->addPoints(array(round($adata['PERSONAL_SCORE'],2),round($adata['PHYSICAL_SCORE'],2),round($adata['SAFETY_SCORE'],2),round($adata['PRETEST_SCORE'],2),round($adata['TEST_SCORE'],2),round($adata['POST_SCORE'],2),round($adata['EQA_SCORE'],2)),"Score".$auditNo);
                $MyData->addPoints(array(round($adata['DIAGNOSED_HIV_ABOVE_15'], 2), round($adata['CANDIDATE_SCREENED_FOR_PARTICIPATION'], 2), round($adata['ELIGIBLE_DURING_REVIEW_PERIOD'], 2), round($adata['ELIGIBLE_AND_DECLINED_REVIEW_PERIOD'], 2), round($adata['DOCUMENTED_AND_REFUSED'], 2), round($adata['PARTICIAPANTS_ENROLLED_IN_RTRI'], 2), round($adata['PARTICIAPANTS_INCORRECTLY_ENROLLED_IN_RTRI'], 2), round($adata['PARTICIAPANTS_CORRECTLY_ENROLLED_IN_RTRI'], 2)), "Audit Performance");
                $MyData->setSerieDescription("Audit Performance " . $auditNo, $auditNo);
                $rgbColor = [];
                //Create a loop., round($adata['RTRI_SCORE'], , round($adata['RTRI_SCORE'], 2)2)
                foreach (array('r', 'g', 'b') as $color) {
                    //Generate a random number between 0 and 255.
                    $rgbColor[$color] = mt_rand(0, 255);
                }
                $MyData->setPalette("Audit Performance" . $auditNo, array("R" => $rgbColor['r'], "G" => $rgbColor['g'], "B" => $rgbColor['b']));
            }
        }
        /* Define the absissa serie */
        $MyData->addPoints(array(
            "HIV above 15",
            "Screened for participation",
            "Eligible during Review",
            "Eligible and declined",
            "Documented and refused",
            "Enrolled in RTRI",
            "Incorrectly Enrolled",
            "Correctly Enrolled",
        ), "Label");
        $MyData->setAbscissa("Label");

        /* Create the pChart object */
        $myPicture = new Image(600, 690, $MyData);

        /* Add a border to the picture */
        $myPicture->drawRectangle(0, 0, 599, 678, array("R" => 0, "G" => 0, "B" => 0));

        $path = FONT_PATH . DIRECTORY_SEPARATOR;
        /* Write the picture title */

        /* Set the default font properties */
        $myPicture->setFontProperties(array("FontName" => $path . "/Forgotte.ttf", "FontSize" => 15, "R" => 80, "G" => 80, "B" => 80));
        /* Enable shadow computing */
        $myPicture->setShadow(true, array("X" => 1, "Y" => 1, "R" => 0, "G" => 0, "B" => 0, "Alpha" => 10));

        /* Create the pRadar object */
        $SplitChart = new Radar();
        /* Draw a radar chart */
        $myPicture->setGraphArea(15, 15, 590, 590);
        $Options = array("Layout" => RADAR_LAYOUT_STAR, "BackgroundGradient" => array("StartR" => 510, "StartG" => 510, "StartB" => 510, "StartAlpha" => 10, "EndR" => 414, "EndG" => 454, "EndB" => 250, "EndAlpha" => 10), "FontName" => $path . "/pf_arma_five.ttf", "FontSize" => 15);
        $SplitChart->drawRadar($myPicture, $MyData, $Options);

        /* Write the chart legend */
        $myPicture->setFontProperties(array("FontName" => $path . "/pf_arma_five.ttf", "FontSize" => 7));
        $myPicture->drawLegend(330, 620, array("Style" => LEGEND_BOX, "Mode" => LEGEND_VERTICAL));

        /* Render the picture (choose the best way) */
        $fileName = 'radar-section-d0-spiv6.png';
        //print_r($fileName);die;
        $result = $myPicture->render(CommonService::userFolder() . DIRECTORY_SEPARATOR . $fileName);
        return $fileName;
    }

    public function addV6DownloadData($params)
    {
        // print_r($params);die;
        $db = $this->sm->get('SpiFormVer6DownloadTable');
        return $db->addDownloadDataDetails($params);
    }

    public function getPerformanceV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getPerformanceV6($params);
    }

    public function getPerformanceLast30DaysV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getPerformanceLast30DaysV6($params);
    }

    public function getPerformanceLast180DaysV6($params = null)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getPerformanceLast180DaysV6();
    }

    public function getAllApprovedSubmissionsV6($sortOrder = 'DESC')
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchAllApprovedSubmissionsV6($sortOrder);
    }

    public function getHighVolumeSites()
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getHighVolumeSites();
    }

    public function getAllApprovedTestingVolumeV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getAllApprovedTestingVolumeV6($params);
    }

    public function getAllSubmissionsV6($sortOrder = 'DESC')
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getAllSubmissionsV6($sortOrder);
    }

    //get all audit round no
    public function getSpiV6FormAuditNo()
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchSpiV6FormAuditNo();
    }

    public function getSpiV6FormUniqueLevelNames()
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchSpiV6FormUniqueLevelNames();
    }

    public function getAllTestingPointTypeV6()
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchAllTestingPointTypeV6();
    }

    public function updateSpiV6Form($params)
    {
        $connection = $this->sm->get(Connection::class);
        $connection->beginTransaction();
        try {
            $db = $this->sm->get('SpiFormVer6Table');
            if (!$db->auditInScope(base64_decode((string) ($params['formId'] ?? '')))) {
                $connection->rollBack();
                return 0;
            }
            $result = $db->updateSpiV6FormDetails($params);
            if ($result > 0) {
                $connection->commit();
                $container = new Container('alert');
                $container->alertMsg = 'Form details updated successfully';
                return $result;
            }
        } catch (\Exception $exc) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }


    public function deleteAuditDataV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        if (!$db->auditInScope($params['deleteId'] ?? null)) {
            return 0;
        }
        return $db->deleteAuditRowData($params);
    }

    public function getZeroQuestionCountsV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getZeroQuestionCountsV6($params);
    }

    public function getSpiV6FormLabels()
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getAllLabels();
    }

    public function getAuditRoundWiseDataV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getAuditRoundWiseDataV6($params);
    }

    // Roundwise Audit Data for Section S0

    public function getAuditRoundWiseSectionS0DataV6($params)
    {
        //echo "ss";die;
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getAuditRoundWiseS0DataV6($params);
    }

    // Roundwise Audit Data for Section D0

    public function getAuditRoundWiseSectionD0DataV6($params)
    {
        //echo "ss";die;
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getAuditRoundWiseD0DataV6($params);
    }

    public function getAllApprovedSubmissionLocationV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchAllApprovedSubmissionLocationV6($params);
    }

    /*
    get section S0 V6
     */

    /*
    get section D0 V6
     */

    public function getTestingPointTypeNamesByTypeV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchTestingPointTypeNamesByTypeV6($params);
    }

    public function getViewDataDetailsV6($params)
    {
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchViewDataDetails($params);
    }

    public function getViewDataS0DetailsV6($params)
    {
        /** @var SpiFormVer6Table  $db */
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchViewDataS0Details($params);
    }

    public function getViewDataD0DetailsV6($params)
    {
        /** @var SpiFormVer6Table  $db */
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchViewDataD0Details($params);
    }

    //get all facility names v6
    public function getAllFacilityNamesV6()
    {
        /** @var SpiFormVer6Table  $db */
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchAllFacilityNames();
    }

    public function getFacilitiesAuditsV6($params)
    {
        /** @var SpiFormVer6Table  $db */
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchFacilitiesAudits($params);
    }

    public function getAllApprovedV6FormSubmissionsTable($params)
    {
        /** @var SpiFormVer6Table  $db */
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->fetchAllApprovedV6FormSubmissionsTable($params);
    }

    public function getSpiV6PendingCount()
    {
        /** @var SpiFormVer6Table  $db */
        $db = $this->sm->get('SpiFormVer6Table');
        return $db->getSpiV6PendingCount();
    }

    public function exportV6FacilityReport($params)
    {
        try {
            $queryContainer = new Container('query');
            $loginContainer = new Container('credo');
            $userName = $loginContainer->login;
            $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
            $auditTable = new EventLogTable($dbConnection);
            $filename = 'facility-report-v6-' . date('d-M-Y-H-i-s') . '.xlsx';
            if (isset($params['dateRange']) && ($params['dateRange'] != "")) {
                $dateRangeDate = explode(" - ", $params['dateRange']);
                $fromDate = '';
                $toDate = '';
                if (isset($dateRangeDate[0]) && trim($dateRangeDate[0]) != "") {
                    $fromDate = $dateRangeDate[0];
                }
                if (isset($dateRangeDate[1]) && trim($dateRangeDate[1]) != "") {
                    $toDate = $dateRangeDate[1];
                }
                $displayDate = $fromDate === $toDate ? "Date : " . $fromDate : "Date : " . $fromDate . " to " . $toDate;
            } else {
                $displayDate = "";
            }

            $stored = $queryContainer->exportQueryV6;
            if (!is_array($stored)) {
                // The list this export reruns was not opened in this session.
                return "";
            }
            $rows = (function () use ($stored): \Generator {
                foreach ($this->sm->get(Connection::class)->iterateAssociative($stored['sql'], $stored['values']) as $aRow) {
                    yield [
                        $aRow['facilityname'],
                        trim((string) ($aRow['assesmentofaudit'] ?? '')) != '' ? CommonService::humanReadableDateFormat($aRow['assesmentofaudit']) : '',
                        $aRow['testingpointtype'],
                        $aRow['PERSONAL_SCORE'],
                        $aRow['PHYSICAL_SCORE'],
                        $aRow['SAFETY_SCORE'],
                        $aRow['PRETEST_SCORE'],
                        $aRow['TEST_SCORE'],
                        $aRow['POST_SCORE'],
                        $aRow['EQA_SCORE'],
                        $aRow['RTRI_SCORE'],
                        $aRow['FINAL_AUDIT_SCORE'],
                        $aRow['AUDIT_SCORE_PERCENTAGE'],
                    ];
                }
            })();
            FacilityReport::write(CommonService::downloadFile($filename), 'Facility Report', $displayDate, ['Facility name', 'Audit Date', 'Testing Point', 'Personnel Training & Certification', 'Physical', 'Safety', 'Pre-Testing', 'Testing', 'Post-Testing', 'External QA', 'RTRI', 'Total', '% Scores'], $rows);
            $subject = '';
            $eventType = 'Export-Facility';
            $action = $userName . ' has exported SPI-RRT Facility Report';
            $resourceName = 'Export-SPI-RRT Facility Report';
            $auditTable->addEventLog($subject, $eventType, $action, $resourceName);
            return $filename;
        } catch (\Exception $exc) {
            error_log("GENERATE-FACILITY-REPORT-EXCEL--" . $exc->getMessage());
            error_log($exc->getTraceAsString());
            return "";
        }
    }

    //get pending facility names v6

    // Finding the odkformsubmissions

    /** The summary line for each score level, by level. */
    private const SCORE_LEVEL_LABELS = [
        0 => 'Level 0(Below 40) : ',
        1 => 'Level 1(40-59)    : ',
        2 => 'Level 2(60-79)    : ',
        3 => 'Level 3(80-89)    : ',
        4 => 'Level 4(90)       : ',
    ];

    /** The V6 columns whose average the all-data export prints under the audits. */
    private const V6_AVERAGED_COLUMNS = [
        'S0_Q_1_SURVEILLANCE_STUDY_PROTOCOL_ELIGIBILITY',
        'S0_Q_2_COUNSELORS_FOLLOWING_PROTOCOL',
        'S0_Q_3_TESTS_RECORDED_RECENCY',
        'S0_Q_4_PROCESS_DOCUMENTED',
        'S0_Q_5_RESULTS_RETURNED_IN_TWO_WEEKS',
        'S0_Q_6_PROTOCOL_VIOLATION_DOCUMENTED',
        'S0_Q_7_DOCUMENTING_PROTOCOL_ERRORS',
        'D0_S_1_DIAGNOSED_HIV_ABOVE_15',
        'D0_S_2_CANDIDATE_SCREENED_FOR_PARTICIPATION',
        'D0_S_3_ELIGIBLE_DURING_REVIEW_PERIOD',
        'D0_S_4_ELIGIBLE_AND_DECLINED_REVIEW_PERIOD',
        'D0_S_5_DOCUMENTED_AND_REFUSED',
        'D0_S_6_PARTICIAPANTS_ENROLLED_IN_RTRI',
        'D0_S_7_PARTICIAPANTS_INCORRECTLY_ENROLLED_IN_RTRI',
        'D0_S_8_PARTICIAPANTS_CORRECTLY_ENROLLED_IN_RTRI',
    ];

    /**
     * Writes the audits of an all-data export: a row of column names, then
     * one row per audit. id, content and token are left out. An audit with a
     * blank or non-numeric score has no score cell, so its later cells shift
     * left. With no audits, the column names row is empty.
     *
     * @param iterable<array<string, mixed>> $rows
     * @param list<string> $summed Columns to add up across the audits.
     * @return array{count: int, auditScore: float, levels: array<int, int>, sums: array<string, float>}
     */
    private function writeAuditRows(Workbook $book, iterable $rows, array $summed = []): array
    {
        $count = 0;
        $auditScore = 0.0;
        $levels = [0, 0, 0, 0, 0];
        $sums = array_fill_keys($summed, 0.0);
        foreach ($rows as $audit) {
            if ($count === 0) {
                $book->addRow(array_keys(array_diff_key($audit, ['id' => 1, 'content' => 1, 'token' => 1])));
            }
            $count++;
            $row = [];
            foreach ($audit as $key => $value) {
                if ($key == 'id' || $key == 'content' || $key == 'token') {
                    continue;
                }
                if (isset($sums[$key]) && is_numeric($value)) {
                    $sums[$key] += $value;
                }
                if ($key == 'AUDIT_SCORE_PERCANTAGE' || $key == 'AUDIT_SCORE_PERCENTAGE') {
                    if (!is_numeric($value)) {
                        continue;
                    }
                    $auditScore += $value;
                    $levels[self::scoreLevel(AuditScore::percent($value))]++;
                }
                if ($key == 'today' || $key == 'assesmentofaudit') {
                    $value = CommonService::humanReadableDateFormat($value);
                }
                $row[] = $value . ($key == 'level_other' ? ' - ' . $value : '');
            }
            $book->addRow($row);
        }
        if ($count === 0) {
            $book->addRow([]);
        }
        return ['count' => $count, 'auditScore' => $auditScore, 'levels' => $levels, 'sums' => $sums];
    }

    /** 0 below 40, 1 from 40, 2 from 60, 3 from 80 and 4 from 90. */
    private static function scoreLevel(float $score): int
    {
        return match (true) {
            $score < 40 => 0,
            $score < 60 => 1,
            $score < 80 => 2,
            $score < 90 => 3,
            default => 4,
        };
    }

    /**
     * The settings of each form version's Central sync: its projects under
     * odkcentral in the config, its table, and its name in the API log and
     * the lock file. Only V6 downloads the photos.
     */
    private const SYNC_FORMS = [
        3 => ['config' => 'spirt', 'table' => 'SpiFormVer3Table', 'name' => 'sync-central-v3', 'photos' => false],
        6 => ['config' => 'spirrt', 'table' => 'SpiFormVer6Table', 'name' => 'sync-central-v6', 'photos' => true],
    ];

    /** Syncs the V3 submissions from ODK Central. See syncOdkCentral(). */
    public function syncOdkCentralV3(?SymfonyStyle $io = null): bool
    {
        return $this->syncOdkCentral(3, $io);
    }

    /** Syncs the V6 submissions from ODK Central. See syncOdkCentral(). */
    public function syncOdkCentralV6(?SymfonyStyle $io = null): bool
    {
        return $this->syncOdkCentral(6, $io);
    }

    /**
     * Syncs the submissions of one form version from ODK Central.
     *
     * Streams OData pages to disk, parses with JsonMachine (no full-response
     * decode), saves per-page so a crash mid-sync only loses the in-flight
     * page, and parallelises media downloads with Guzzle Pool. Driven by an
     * optional SymfonyStyle for progress / sign-of-life.
     *
     * Returns true when every project synced in full. Returns false when
     * another sync of this version holds the lock, a project failed, or a
     * submission was not saved in full. It tries every project either way.
     */
    private function syncOdkCentral(int $formVersion, ?SymfonyStyle $io): bool
    {
        $form = self::SYNC_FORMS[$formVersion];
        $configResult = $this->sm->get('Config');
        $projects = $configResult['odkcentral'][$form['config']] ?? [];
        if (!is_array($projects) || $projects === []) {
            $io?->warning("No {$form['config']} projects configured under odkcentral.");
            return true;
        }

        // Two syncs at once can both store the same submission, as each
        // checks for it before it inserts. A long first sync must not
        // overlap the next scheduled one. The lock ends with the process.
        $varFolder = dirname(__DIR__, 5) . '/var';
        if (!is_dir($varFolder)) {
            @mkdir($varFolder, 0775, true);
        }
        $lock = @fopen("$varFolder/{$form['name']}.lock", 'c');
        if ($lock === false) {
            throw new \RuntimeException("Cannot open the sync lock in $varFolder");
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            $io?->warning("Another V$formVersion sync is running, so this one stops.");
            return false;
        }

        $allSynced = true;
        foreach ($projects as $item) {
            if (empty($item['url']) || empty($item['projectId']) || empty($item['formId'])) {
                $io?->warning('Skipping project entry: missing url / projectId / formId.');
                continue;
            }
            try {
                if (!$this->syncProject($formVersion, $item, $io)) {
                    $allSynced = false;
                }
            } catch (\Throwable $e) {
                // One bad project shouldn't abort the rest of the sync.
                $allSynced = false;
                $io?->error(sprintf(
                    'Project %s/%s failed: %s',
                    $item['projectId'] ?? '?',
                    $item['formId'] ?? '?',
                    $e->getMessage()
                ));
                error_log($e->getMessage());
                error_log($e->getTraceAsString());
            }
        }
        return $allSynced;
    }

    /** Page size for the OData submissions listing. */
    private const ODATA_PAGE_SIZE = 50;

    /** Concurrency for parallel media file / corrective-action fetches per page. */
    private const POOL_CONCURRENCY = 5;

    /** Per-request timeout (seconds) for pooled fetches — short enough that a
     *  slow upstream doesn't stall a whole page. The outer page GET keeps its
     *  larger 300s budget on the Client itself. */
    private const POOL_REQUEST_TIMEOUT = 30;

    /** Media fields nested under a section key. */
    private const MEDIA_FIELDS_SECTIONED = [
        'PERSONALPHOTO' => 'SPIRRT',
        'PHYSICALPHOTO' => 'PHYSICAL',
        'SAFETYPHOTO'   => 'SAFETY',
        'PRETESTPHOTO'  => 'PRETEST',
        'TESTPHOTO'     => 'TEST',
        'POSTTESTPHOTO' => 'POSTTEST',
        'EQAPHOTO'      => 'EQA',
        'RTRIPHOTO'     => 'RTRI_SECTION',
    ];

    /** Media fields at the top level of the submission. */
    private const MEDIA_FIELDS_FLAT = ['sitephoto', 'sitephoto2', 'auditorSignature'];

    /** Returns false when a submission was not saved in full. */
    private function syncProject(int $formVersion, array $item, ?SymfonyStyle $io): bool
    {
        $form = self::SYNC_FORMS[$formVersion];
        $spirrtURL = rtrim((string) $item['url'], '/');
        $projectId = $item['projectId'];
        $formId = $item['formId'];
        $email = $item['email'] ?? '';
        $password = $item['password'] ?? '';

        $io?->section(sprintf('%s / project=%s form=%s', $spirrtURL, $projectId, $formId));

        /** @var SpiFormVer3Table|SpiFormVer6Table $formTable */
        $formTable = $this->sm->get($form['table']);
        $fetchFrom = $this->syncCheckpoint($formVersion, $projectId, $formId);

        $baseUrl = $spirrtURL . "/v1/projects/$projectId/forms/$formId";
        $startUrl = "$baseUrl.svc/Submissions?\$top=" . self::ODATA_PAGE_SIZE . '&$count=true';
        if ($fetchFrom !== null) {
            $startUrl .= '&$filter=' . urlencode("__system/submissionDate ge $fetchFrom");
        }

        $httpClient = new Client([
            'base_uri' => $baseUrl,
            'cookies'  => true,
            'timeout'  => 300,
            'handler'  => $this->buildLoggingHandler($form['name']),
        ]);

        // Authenticate and obtain a session token.
        $authResp = $httpClient->post('/v1/sessions', [
            'json' => ['email' => $email, 'password' => $password],
        ]);
        if ($authResp->getStatusCode() !== 200) {
            $io?->error('Auth failed: HTTP ' . $authResp->getStatusCode());
            return false;
        }
        $authBody = json_decode($authResp->getBody()->getContents(), true);
        $authToken = $authBody['token'] ?? null;
        if (!$authToken) {
            $io?->error('Auth response had no token.');
            return false;
        }
        $authHeaders = ['Authorization' => 'Bearer ' . $authToken];

        $progress = null;
        $totalSeen = 0;
        $pageNumber = 0;
        $nextUrl = $startUrl;
        // Submission dates, as Central writes them, of the newest submission
        // seen and of each one this run could not save in full.
        $newestSeen = '';
        $failedDates = [];
        $savedCount = 0;

        while ($nextUrl !== null) {
            $pageNumber++;
            $tmpPath = tempnam(sys_get_temp_dir(), 'odk-page-');

            // Stream the OData page straight to disk — never holds the whole
            // JSON in PHP memory.
            $pageResp = $httpClient->get($nextUrl, [
                'headers' => $authHeaders,
                'sink'    => $tmpPath,
            ]);
            if ($pageResp->getStatusCode() !== 200) {
                @unlink($tmpPath);
                throw new \RuntimeException("Page $pageNumber HTTP " . $pageResp->getStatusCode());
            }

            // Peek at metadata (count, nextLink) by regex on the first chunk
            // of the file. A JsonMachine root-pointer pass would eagerly parse
            // the `value` array just to reach `@odata.nextLink` — defeating
            // the streaming. The metadata keys are simple top-level scalars
            // that ODK Central emits before `value`, so a head-of-file scan
            // is reliable and ~free.
            [$odataCount, $nextLink] = $this->readPageMetadataV6($tmpPath);

            if ($progress === null && $io !== null && $odataCount !== null && $odataCount > 0) {
                $progress = $io->createProgressBar($odataCount);
                $progress->setFormat(' %current%/%max% [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s% %message%');
                $progress->setMessage('starting…');
                $progress->start();
            }

            // Stream submissions. The inner foreach is now pure parsing — no
            // HTTP, no FS work — so the progress bar advances smoothly. CA
            // and media fetches are pooled together AFTER the page is parsed.
            $submissions = Items::fromFile($tmpPath, [
                'pointer' => '/value',
                'decoder' => new \JsonMachine\JsonDecoder\ExtJsonDecoder(true),
            ]);

            $page = [];
            foreach ($submissions as $submission) {
                $submission = (array) $submission;
                $page[] = $submission;
                $totalSeen++;
                $newestSeen = max($newestSeen, (string) ($submission['__system']['submissionDate'] ?? ''));

                $progress?->setMessage(sprintf('p%d sub %s', $pageNumber, substr((string) ($submission['__id'] ?? ''), -8)));
                $progress?->advance();
            }
            unset($submissions);

            // The checkpoint brings back submissions that are stored already.
            // Only the new ones are saved, with their corrective actions. A
            // stored one gets only the photos missing on disk: those that
            // failed to download before. A stored audit's files are complete,
            // as a file gets its name only once its download finishes.
            $stored = $formTable->storedInstanceIds(array_map(
                static fn(array $submission): string => (string) ($submission['meta']['instanceID'] ?? ''),
                $page,
            ));
            $batch = [];
            $correctiveActions = [];
            $caRequests = [];
            $mediaRequests = [];
            foreach ($page as $submission) {
                $submissionDate = (string) ($submission['__system']['submissionDate'] ?? '');
                $isStored = isset($stored[(string) ($submission['meta']['instanceID'] ?? '')]);
                $photos = $form['photos'] ? $this->collectMediaRequestsV6($submission, $baseUrl) : [];
                foreach ($photos as $req) {
                    if (!$isStored || !is_file($req['sink'])) {
                        $mediaRequests[] = $req + ['submissionDate' => $submissionDate];
                    }
                }
                if ($isStored) {
                    continue;
                }
                $batch[] = $submission;
                if (!empty($submission['correctiveaction@odata.navigationLink'])) {
                    $caRequests[] = [
                        'submissionId'   => $submission['__id'] ?? null,
                        'submissionDate' => $submissionDate,
                        'url'            => $baseUrl . '.svc/' . $submission['correctiveaction@odata.navigationLink'],
                    ];
                }
            }
            unset($page);

            // Pool corrective-action fetches — used to be sequential inside
            // the inner foreach, where a single slow upstream stalled the
            // whole page. Pooled with a real per-request timeout, one bad
            // submission no longer hangs the rest.
            if ($caRequests !== []) {
                $this->displayMessage($progress, sprintf('p%d fetching %d corrective actions…', $pageNumber, count($caRequests)));
                [$correctiveActions, $caFailed] = $this->fetchCorrectiveActionsPoolV6($httpClient, $authHeaders, $caRequests, $io);
                // An audit is saved with its corrective actions or not at all,
                // so the next run fetches it again.
                if ($caFailed !== []) {
                    $batch = array_values(array_filter(
                        $batch,
                        static fn(array $submission): bool => !isset($caFailed[(string) ($submission['__id'] ?? '')]),
                    ));
                    array_push($failedDates, ...array_values($caFailed));
                }
            }

            // Pool media downloads — each request carries its own `sink` so
            // Guzzle streams straight to disk.
            if ($mediaRequests !== []) {
                $this->displayMessage($progress, sprintf('p%d downloading %d media…', $pageNumber, count($mediaRequests)));
                array_push($failedDates, ...$this->downloadMediaPoolV6($httpClient, $authHeaders, $mediaRequests, $io));
            }

            // Per-page save: bounded memory regardless of backlog size, and
            // each page acts as a crash-recovery checkpoint.
            if ($batch !== []) {
                $this->displayMessage($progress, sprintf('p%d saving %d rows…', $pageNumber, count($batch)));
                $saveFailures = $formTable->saveOdkCentralData($batch, $correctiveActions, $projectId, $formId);
                $savedCount += count($batch) - count($saveFailures);
                array_push($failedDates, ...$saveFailures);
            }

            @unlink($tmpPath);
            unset($batch, $correctiveActions, $caRequests, $mediaRequests);
            gc_collect_cycles();

            $nextUrl = $nextLink; // null when the server stops paging
        }

        $progress?->setMessage('done');
        $progress?->finish();
        $io?->newLine(2);

        // The run is complete, so the checkpoint moves: to the earliest
        // submission not saved in full, or else to the newest one seen.
        if ($failedDates !== []) {
            sort($failedDates);
            $this->saveSyncCheckpoint($formVersion, $projectId, $formId, $failedDates[0]);
            $io?->warning(sprintf(
                '%d submission(s) were not saved in full. The next run fetches again from %s.',
                count(array_unique($failedDates)),
                $failedDates[0] === '' ? 'the start' : $failedDates[0],
            ));
        } elseif ($newestSeen !== '') {
            $this->saveSyncCheckpoint($formVersion, $projectId, $formId, $newestSeen);
        }

        if ($savedCount === 0 && $failedDates === []) {
            $io?->writeln('<info>Nothing new to sync — already up to date.</info>');
        } else {
            $io?->success(sprintf('Saved %d new submission(s) of %d fetched, across %d page(s).', $savedCount, $totalSeen, $pageNumber));
        }
        return $failedDates === [];
    }

    /**
     * The submission date a sync of this form resumes from, in Central's
     * format, or null to fetch every submission.
     */
    private function syncCheckpoint(int $formVersion, $projectId, $formId): ?string
    {
        $fetchFrom = $this->sm->get(Connection::class)->fetchOne(
            'SELECT fetch_from FROM central_sync_checkpoint WHERE form_version = ? AND central_project_id = ? AND central_form_id = ?',
            [$formVersion, $projectId, $formId],
        );
        if ($fetchFrom === false || $fetchFrom === null) {
            return null;
        }
        $date = DateTime::createFromFormat('Y-m-d H:i:s.v', (string) $fetchFrom, new DateTimeZone('UTC'))
            ?: DateTime::createFromFormat('Y-m-d H:i:s', (string) $fetchFrom, new DateTimeZone('UTC'));
        return $date instanceof DateTime ? $date->format('Y-m-d\TH:i:s.v\Z') : null;
    }

    /**
     * Stores the submission date, in Central's format, that the next sync of
     * this form resumes from. '' or a date that does not parse removes the
     * checkpoint, so the next sync fetches every submission.
     */
    private function saveSyncCheckpoint(int $formVersion, $projectId, $formId, string $submissionDate): void
    {
        $db = $this->sm->get(Connection::class);
        $key = [$formVersion, $projectId, $formId];
        $date = $submissionDate === '' ? false : date_create_immutable($submissionDate);
        if ($date === false) {
            $db->executeStatement('DELETE FROM central_sync_checkpoint WHERE form_version = ? AND central_project_id = ? AND central_form_id = ?', $key);
            return;
        }
        $db->executeStatement(
            'INSERT INTO central_sync_checkpoint (form_version, central_project_id, central_form_id, fetch_from, updated_on) VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE fetch_from = VALUES(fetch_from), updated_on = VALUES(updated_on)',
            [...$key, $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v'), CommonService::getDateTime()],
        );
    }

    /**
     * Build a flat list of media download descriptors for a single submission.
     * Returns ['url' => string, 'sink' => string] entries — no I/O is done here.
     */
    private function collectMediaRequestsV6(array $submission, string $baseUrl): array
    {
        // Normalise the legacy/renamed section keys so the field lookup below
        // works regardless of which form version we got.
        $submission['SPIRRT']       = $submission['SPIRRT']       ?? $submission['SPIRT']        ?? null;
        $submission['EQA']          = $submission['EQA']          ?? $submission['EXTERNALQA']   ?? null;
        $submission['RTRI_SECTION'] = $submission['INFECTIONSUR'] ?? $submission['RTRI_SECTION'] ?? null;

        $submissionId = (string) ($submission['__id'] ?? '');
        if ($submissionId === '') {
            return [];
        }

        $uuid = str_replace('uuid:', '', $submissionId);
        $rootDir = CommonService::privateUploadFolder('media-attachments');
        $subDir  = $rootDir . DIRECTORY_SEPARATOR . $uuid;
        // mkdir checks are batched once per submission rather than once per
        // file; cheap and avoids the race on the inner @mkdir.
        if (!is_dir($rootDir)) {
            @mkdir($rootDir, 0777, true);
        }

        $requests = [];
        foreach (self::MEDIA_FIELDS_SECTIONED as $field => $section) {
            $name = $submission[$section][$field] ?? null;
            if ($name) {
                $requests[] = $this->buildMediaRequest($baseUrl, $submissionId, $subDir, $name);
            }
        }
        foreach (self::MEDIA_FIELDS_FLAT as $field) {
            $name = $submission[$field] ?? null;
            if ($name) {
                $requests[] = $this->buildMediaRequest($baseUrl, $submissionId, $subDir, $name);
            }
        }

        if ($requests !== [] && !is_dir($subDir)) {
            @mkdir($subDir, 0777, true);
        }

        return $requests;
    }

    private function buildMediaRequest(string $baseUrl, string $submissionId, string $subDir, string $fileName): array
    {
        return [
            'url'  => $baseUrl . '/submissions/' . $submissionId . '/attachments/' . $fileName,
            'sink' => $subDir . DIRECTORY_SEPARATOR . $fileName,
        ];
    }

    /**
     * Download an entire page's media in parallel. Each request is yielded as
     * a function returning a Guzzle promise so it carries its own `sink`
     * option — Guzzle streams the body straight to disk; nothing is held in
     * PHP memory.
     */
    /**
     * @return list<string> The submission date of each failed download. A
     *         file Central does not have (404) is not a failure.
     */
    private function downloadMediaPoolV6(Client $client, array $authHeaders, array $requests, ?SymfonyStyle $io): array
    {
        $failedDates = [];
        $requestGenerator = function () use ($client, $requests, $authHeaders) {
            foreach ($requests as $req) {
                yield function () use ($client, $req, $authHeaders) {
                    // The file gets its name only once it is complete, so a
                    // later sync never mistakes a cut-off download for a photo.
                    return $client->getAsync($req['url'], [
                        'headers' => $authHeaders,
                        'sink'    => $req['sink'] . '.part',
                        'timeout' => self::POOL_REQUEST_TIMEOUT,
                    ]);
                };
            }
        };

        $pool = new Pool($client, $requestGenerator(), [
            'concurrency' => self::POOL_CONCURRENCY,
            'fulfilled'   => function ($response, $index) use ($requests, $io, &$failedDates) {
                $sink = $requests[$index]['sink'];
                if (!rename($sink . '.part', $sink)) {
                    $io?->writeln("<comment>media download failed: could not write $sink</comment>");
                    $failedDates[] = (string) ($requests[$index]['submissionDate'] ?? '');
                }
            },
            'rejected'    => function ($reason, $index) use ($requests, $io, &$failedDates) {
                $url = $requests[$index]['url'] ?? '?';
                $msg = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
                $io?->writeln("<comment>media download failed: $url ($msg)</comment>");
                $missing = $reason instanceof \GuzzleHttp\Exception\ClientException && $reason->getResponse()->getStatusCode() === 404;
                if (!$missing) {
                    $failedDates[] = (string) ($requests[$index]['submissionDate'] ?? '');
                }
                if (isset($requests[$index]['sink']) && is_file($requests[$index]['sink'] . '.part')) {
                    @unlink($requests[$index]['sink'] . '.part');
                }
            },
        ]);
        $pool->promise()->wait();
        return $failedDates;
    }

    /**
     * Fetch corrective-actions for every submission on a page in parallel.
     * Was sequential inside the inner foreach, where a single slow upstream
     * would stall the whole page (see "stuck at 48/1467" report 2026-05-25).
     *
     * @param array<int, array{submissionId: ?string, submissionDate: string, url: string}> $requests
     * @return array{0: array<string, array>, 1: array<string, string>} The
     *         corrective actions by submission ID, and the submission date of
     *         each failed fetch by submission ID.
     */
    private function fetchCorrectiveActionsPoolV6(Client $client, array $authHeaders, array $requests, ?SymfonyStyle $io): array
    {
        $out = [];
        $failed = [];

        $gen = function () use ($client, $requests, $authHeaders) {
            foreach ($requests as $req) {
                yield function () use ($client, $req, $authHeaders) {
                    return $client->getAsync($req['url'], [
                        'headers' => $authHeaders,
                        'timeout' => self::POOL_REQUEST_TIMEOUT,
                    ]);
                };
            }
        };

        $pool = new Pool($client, $gen(), [
            'concurrency' => self::POOL_CONCURRENCY,
            'fulfilled'   => function ($response, $index) use ($requests, &$out, &$failed) {
                $submissionId = $requests[$index]['submissionId'] ?? null;
                if ($submissionId === null) {
                    return;
                }
                if ($response->getStatusCode() !== 200) {
                    $failed[$submissionId] = $requests[$index]['submissionDate'];
                    return;
                }
                $body = $response->getBody()->getContents();
                if ($body === '') {
                    $out[$submissionId] = [];
                    return;
                }
                $decoded = json_decode($body, true);
                $out[$submissionId] = $decoded['value'] ?? [];
            },
            'rejected'    => function ($reason, $index) use ($requests, $io, &$failed) {
                $url = $requests[$index]['url'] ?? '?';
                $msg = $reason instanceof \Throwable ? $reason->getMessage() : (string) $reason;
                $io?->writeln("<comment>corrective-action fetch failed: $url ($msg)</comment>");
                $failed[(string) ($requests[$index]['submissionId'] ?? '')] = $requests[$index]['submissionDate'];
            },
        ]);
        $pool->promise()->wait();

        return [$out, $failed];
    }

    /**
     * Read @odata.count and @odata.nextLink by scanning the head of the
     * downloaded page file. ODK Central emits these as top-level scalars
     * before the `value` array, so a small head-of-file read is enough —
     * far cheaper than a streaming JSON pass that would otherwise have to
     * walk past the value array to reach the nextLink.
     *
     * @return array{0: ?int, 1: ?string} [count, nextLink]
     */
    private function readPageMetadataV6(string $path): array
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return [null, null];
        }
        // 16 KB head is plenty: both scalars come before `value`, which is
        // the only thing here that gets large.
        $head = (string) fread($fh, 16384);
        fclose($fh);

        $count = null;
        $nextLink = null;
        if (preg_match('/"@odata\.count"\s*:\s*(\d+)/', $head, $m)) {
            $count = (int) $m[1];
        }
        if (preg_match('/"@odata\.nextLink"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $head, $m)) {
            // The nextLink is a JSON string; decode the standard escapes
            // (`\/`, `\"`, etc.) the simple way — wrap in quotes and decode.
            $decoded = json_decode('"' . $m[1] . '"');
            $nextLink = is_string($decoded) ? $decoded : $m[1];
        }
        return [$count, $nextLink];
    }

    /**
     * Update the progress bar message AND force a redraw. Symfony ProgressBar
     * doesn't redraw on setMessage alone, so pool phases (CA fetch, media
     * downloads, save) would otherwise leave the previous "p1 sub …" message
     * stuck on screen while the bar appears frozen.
     */
    private function displayMessage(?ProgressBar $progress, string $message): void
    {
        if ($progress === null) {
            return;
        }
        $progress->setMessage($message);
        $progress->display();
    }

    public function getV6DownloadDataList()
    {
        $db = $this->sm->get('SpiFormVer6DownloadTable');
        $result = $db->fetchDownloadDataList();
        if (!$result['downloadResult']) {
            return;
        }
        $requestId = (int) $result['downloadResult']['r_download_id'];
        $scope = $this->sm->get('UsersTable')->scopeOf((int) $result['downloadResult']['user']);
        $forms = $this->auditsInScope($result['formResult'], $scope, $this->sm->get('SpiFormVer6Table'));
        if (count($forms) > 0) {
            $folderPath = self::bulkDownloadFolder('v6-request-' . $requestId);
            $this->writeAuditPdfs($forms, 6, $folderPath);
            $zipFileName = 'SPI-RRT-audits-bulk-download-' . $requestId . '-' . date('d-m-y-h-i-s') . ".zip";
            CommonService::zipFolder($folderPath, self::bulkDownloadFolder() . DIRECTORY_SEPARATOR . $zipFileName);
            // now we can remove the $folderPath
            CommonService::rmdirRecursive($folderPath);
            $db->setArchive($requestId, $zipFileName, implode(',', array_map('intval', array_column($forms, 'id'))));
        }
    }

    /**
     * Writes one PDF for each audit into a folder.
     *
     * @param array<array<string, mixed>> $forms
     */
    private function writeAuditPdfs(array $forms, int $version, string $folderPath): void
    {
        $configData = $this->sm->get('GlobalTable')->getGlobalConfig();
        $view = new ViewRenderer(APPLICATION_PATH . '/templates', new ViewHelpers([]));
        $pdf = new ReportPdf($configData);
        $form = $version === 3 ? 'SPI-RT' : 'SPI-RRT';
        foreach ($forms as $formData) {
            $body = $view->render('application/pdf-audit', [
                'formData' => $formData,
                'version' => $version,
                'configData' => $configData,
            ]);
            // The audit id keeps two PDFs written in the same second apart.
            $fileName = "$form-CHECKLIST-" . (int) $formData['id'] . '-' . date('d-M-Y-H-i-s') . '.pdf';
            CommonService::saveFile($folderPath . DIRECTORY_SEPARATOR . $fileName, $pdf->render("$form Checklist", $body));
        }
    }

    /**
     * The bulk download requests the signed-in user made, newest first. A
     * Super Admin sees everyone's.
     */
    public function getBulkDownloads(string $version): array
    {
        return $this->bulkDownloadTable($version)->fetchRequestsForUser();
    }

    /**
     * The archive of one bulk download request, if the signed-in user made
     * the request or is a Super Admin. Null otherwise, and when the file is
     * gone.
     */
    public function getBulkDownloadPath(string $version, mixed $requestId): ?string
    {
        $archive = $this->bulkDownloadTable($version)->fetchArchiveForUser($requestId);
        if ($archive === null) {
            return null;
        }
        // The archive is served only while every audit in it is still in the
        // user's scope. A changed mapping or token, or an audit moved to
        // another facility, refuses it, and the user requests a new one. The
        // scope is read from the database, not the session, so a change
        // applies without waiting for the next login.
        $scope = $this->sm->get('UsersTable')->scopeOf((int) (new Container('credo'))->userId);
        $forms = array_map(fn(string $id): array => ['id' => $id], array_filter(explode(',', $archive['audit_ids']), fn(string $id): bool => $id !== ''));
        $auditTable = $this->sm->get($version === 'v3' ? 'SpiFormVer3Table' : 'SpiFormVer6Table');
        if ($scope === null || $forms === [] || count($this->auditsInScope($forms, $scope, $auditTable)) !== count($forms)) {
            return null;
        }
        $path = self::bulkDownloadFolder() . DIRECTORY_SEPARATOR . basename($archive['file_name']);
        return is_file($path) ? $path : null;
    }

    private function bulkDownloadTable(string $version): \Application\Model\SpiFormVer3DownloadTable|\Application\Model\SpiFormVer6DownloadTable
    {
        return match ($version) {
            'v3' => $this->sm->get('SpiFormVer3DownloadTable'),
            'v6' => $this->sm->get('SpiFormVer6DownloadTable'),
            default => throw new \InvalidArgumentException("Unknown form version $version"),
        };
    }

    /**
     * Where bulk download archives live, or a subfolder of it, created on
     * first use. It sits outside the web root, so an archive is reachable
     * only through the download action and its requester check.
     */
    private static function bulkDownloadFolder(string $subfolder = ''): string
    {
        $folder = APPLICATION_PATH . '/var/bulk-pdf' . ($subfolder === '' ? '' : DIRECTORY_SEPARATOR . $subfolder);
        if (!is_dir($folder) && !mkdir($folder, 0775, true) && !is_dir($folder)) {
            throw new \RuntimeException("Cannot create $folder");
        }
        return $folder;
    }

    /**
     * The audits of a queued bulk download that its requester may see. The
     * command runs with no one signed in, so the check runs under the
     * requester's scope (UsersTable::scopeOf()), the same check that guards
     * opening one audit. A requester who is gone or inactive has a null scope
     * and gets nothing.
     *
     * @param array<int, array<string, mixed>> $forms
     * @param array<string, mixed>|null $scope
     * @return list<array<string, mixed>>
     */
    private function auditsInScope(array $forms, ?array $scope, SpiFormVer3Table|SpiFormVer6Table $table): array
    {
        if ($scope === null) {
            return [];
        }
        $session = new Container('credo');
        $signedIn = $_SESSION['credo'];
        foreach ($scope as $key => $value) {
            $session->$key = $value;
        }
        try {
            return array_values(array_filter($forms, fn(array $form): bool => $table->auditInScope($form['id'] ?? null)));
        } finally {
            $_SESSION['credo'] = $signedIn;
        }
    }

    public function getDistrictByProvince($params)
    {
        $db = $this->sm->get('SpiRtFacilitiesTable');
        return $db->fetchDistrictByProvince($params);
    }

    public function exportViewDataV6($params)
    {
        try {
            $params = $params->data;
            $queryContainer = new Container('query');
            $loginContainer = new Container('credo');
            $outputScore = [];
            $dbConnection = $this->sm->get(\Doctrine\DBAL\Connection::class);
            $username = $loginContainer->login;
            $trackTable = new EventLogTable($dbConnection);
            $displayDate = "";
            if (isset($params[4]['value']) && ($params[4]['value'] != "")) {
                $dateRangeDate = explode(" - ", $params[4]['value']);
                $fromDate = '';
                $toDate = '';
                if (isset($dateRangeDate[0]) && trim($dateRangeDate[0]) != "") {
                    $fromDate = $dateRangeDate[0];
                }
                if (isset($dateRangeDate[1]) && trim($dateRangeDate[1]) != "") {
                    $toDate = $dateRangeDate[1];
                }
                $displayDate = $fromDate === $toDate ? "Date Range : " . $fromDate : "Date Range : " . $fromDate . " to " . $toDate;
            } else {
                $displayDate = "Date Range : ";
            }
            $auditRndNo = isset($params[3]['value']) && ($params[3]['value'] != "") ? "Audit Round No. : " . $params[3]['value'] : "Audit Round No. : ";
            $levelData = isset($params[7]['value']) && ($params[7]['value'] != "") ? "Level : " . $params[7]['value'] : "Level : ";
            $affiliation = isset($params[10]['value']) && ($params[10]['value'] != "") ? "Affiliation : " . $params[10]['value'] : "Affiliation : ";
            $province = isset($params[8]['value']) && ($params[8]['value'] != "") ? "Province : " . $params[8]['value'] : "Province : ";
            $scoreLevel = isset($params[7]['value']) && ($params[7]['value'] != "") ? "Score Level : " . $params[7]['value'] : "Score Level : ";
            $testPoint = isset($params[5]['value']) && ($params[5]['value'] != "") ? "Type of Testing Point : " . $params[5]['value'] : "Type of Testing Point : ";
            $source = $params[0]['value'];

            $stored = $queryContainer->exportViewDataV6Query;
            if (!is_array($stored)) {
                // The list this export reruns was not opened in this session.
                return "";
            }
            $rows = $this->sm->get(Connection::class)->iterateAssociative($stored['sql'], $stored['values']);
            $count = 0;

            $auditScore = 0;
            $levelZero = [];
            $levelOne = [];
            $levelTwo = [];
            $levelThree = [];
            $levelFour = [];

            // An unrecognised source exports an empty sheet rather than failing.
            $excelName = 'audit-export';
            $headerRow = [];
            $fieldNames = [];
            if ($source == 'apall') { // source
                $headerRow = ['Overall Audit Performance'];
                $excelName = 'overall-audit-performance';
            } else if ($source == 'apl180') {
                $excelName = 'performance-last-180-days';
                $headerRow = ['Performance - Last 180 days'];
            } else if ($source == 'ap') {
                $excelName = 'audit-performance';
                $headerRow = ['Audit Performance'];
            } else if ($source == 'hv') {
                $headerRow = ['Performance of High Volume Sites'];
                $excelName = 'performance-of-high-volume-sites';
                $fieldNames = ['Date of Audit', 'Facility Name', 'Testing Point Name', 'Monthly Test Volume', 'Testers', 'Level'];
            } else if ($source == 'la') {
                $excelName = 'latest-audits';
                $headerRow = ['Latest Audits'];
                $fieldNames = ['Date of Audit', 'Facility Name', 'Testing Point Name', 'Audit Score Percentage', 'Testing Volume'];
            } else if ($source == 'ad') {
                $excelName = 'audit-dates';
                $headerRow = ['Audit Dates'];
                $fieldNames = ['Audit Date', 'Audit Count'];
            } else if ($source == 'apspi') {
                $excelName = 'audit-performance';
                $headerRow = ['Audit Performance'];
                $fieldNames = ['Audit Date', 'Personal Training and Certifications', 'Physical Facility', 'Saftey', 'Pre-Testing Phase', 'Testing Phase', 'Post-Testing Phase', 'External Quality Assessment'];
            }

            $filename = $excelName . ' - ' . time() . '.xlsx';
            $book = new Workbook(CommonService::downloadFile($filename), ['A1:Q1']);
            $book->addRow($headerRow);
            if ($source == 'apl180' || $source == 'apall' || $source == 'ap') {
                $data = [$displayDate, $auditRndNo, $levelData, $affiliation, $province, $scoreLevel, $testPoint];
                $fieldNames = ['Facility Id', 'Facility Name', 'Audit Round No.', 'Audit Date', 'Testing Point Type', 'Testing Point Name', 'Level', 'Affiliation', 'Score Level', 'Percentage'];
                $book->addRow($data);
            }

            $book->addRow($fieldNames);
            foreach ($rows as $aRow) {
                $count++;
                // The audit dates source selects no score.
                $scorePer = round((float) ($aRow['AUDIT_SCORE_PERCENTAGE'] ?? 0));
                $row = [];
                $level = null;
                if ($source == 'hv' || $source == 'la' || $source == 'apall' || $source == 'apl180' || $source == 'ap') {
                    // A blank score counts as 0, as the list's summary counts it.
                    $auditScore += (float) $aRow['AUDIT_SCORE_PERCENTAGE'];
                    if (isset($scorePer) && $scorePer < 40) {
                        $level = 0;
                        $levelZero[] = $aRow['AUDIT_SCORE_PERCENTAGE'];
                    } elseif (isset($scorePer) && $scorePer >= 40 && $scorePer < 60) {
                        $level = 1;
                        $levelOne[] = $aRow['AUDIT_SCORE_PERCENTAGE'];
                    } elseif (isset($scorePer) && $scorePer >= 60 && $scorePer < 80) {
                        $level = 2;
                        $levelTwo[] = $aRow['AUDIT_SCORE_PERCENTAGE'];
                    } elseif (isset($scorePer) && $scorePer >= 80 && $scorePer < 90) {
                        $level = 3;
                        $levelThree[] = $aRow['AUDIT_SCORE_PERCENTAGE'];
                    } elseif (isset($scorePer) && $scorePer >= 90) {
                        $level = 4;
                        $levelFour[] = $aRow['AUDIT_SCORE_PERCENTAGE'];
                    }
                }
                if ($source == 'hv') {
                    $row[] = CommonService::humanReadableDateFormat($aRow['assesmentofaudit']);
                    $row[] = ucwords((string) $aRow['facilityname']);
                    $row[] = (isset($aRow['testingpointname']) && $aRow['testingpointname'] != "" ? $aRow['testingpointname'] : $aRow['testingpointtype']);
                    $row[] = (isset($aRow['client_tested_HIV_PM']) ? $aRow['client_tested_HIV_PM'] : 0);
                    $row[] = (isset($aRow['NumberofTester']) ? $aRow['NumberofTester'] : 0);
                    $row[] = $level;
                } elseif ($source == 'la') {
                    $row[] = CommonService::humanReadableDateFormat($aRow['assesmentofaudit']);
                    $row[] = ucwords((string) $aRow['facilityname']);
                    $row[] = (isset($aRow['testingpointname']) && $aRow['testingpointname'] != "" ? $aRow['testingpointname'] : $aRow['testingpointtype']);
                    $row[] = round((float) ($aRow['AUDIT_SCORE_PERCENTAGE']), 2);
                    $row[] = (isset($aRow['client_tested_HIV_PM']) ? $aRow['client_tested_HIV_PM'] : 0);
                } elseif ($source == 'ad') {
                    $row[] = CommonService::humanReadableDateFormat($aRow['assesmentofaudit']);
                    $row[] = $aRow['totalDataPoints'];
                } elseif ($source == 'apall' || $source == 'apl180' || $source == 'ap') {
                    $row[] = $aRow['facilityid'];
                    $row[] = ucwords((string) $aRow['facilityname']);
                    $row[] = $aRow['auditroundno'];
                    $row[] = CommonService::humanReadableDateFormat($aRow['assesmentofaudit']);
                    $row[] = ucwords((string) $aRow['testingpointtype']);
                    $row[] = (strtolower((string) $aRow['testingpointtype']) == 'other') ? ucwords((string) $aRow['testingpointtype_other']) : ucwords((string) $aRow['testingpointname']);
                    $row[] = ucwords((string) $aRow['level']);
                    $row[] = ucwords((string) $aRow['affiliation']);
                    $row[] = $level;
                    $row[] = round((float) ($aRow['AUDIT_SCORE_PERCENTAGE']), 2);
                } elseif ($source == 'apspi') {
                    $row[] = CommonService::humanReadableDateFormat($aRow['assesmentofaudit']);
                    $row[] = round((float) ($aRow['PERSONAL_SCORE']), 2);
                    $row[] = round((float) ($aRow['PHYSICAL_SCORE']), 2);
                    $row[] = round((float) ($aRow['SAFETY_SCORE']), 2);
                    $row[] = round((float) ($aRow['PRETEST_SCORE']), 2);
                    $row[] = round((float) ($aRow['TEST_SCORE']), 2);
                    $row[] = round((float) ($aRow['POST_SCORE']), 2);
                    $row[] = round((float) ($aRow['EQA_SCORE']), 2);
                }
                $book->addRow($row);
            }
            $outputScore['avgAuditScore'] = ($count > 0) ? round($auditScore / $count, 2) : 0;
            $outputScore['levelZeroCount'] = count($levelZero);
            $outputScore['levelOneCount'] = count($levelOne);
            $outputScore['levelTwoCount'] = count($levelTwo);
            $outputScore['levelThreeCount'] = count($levelThree);
            $outputScore['levelFourCount'] = count($levelFour);

            if ($source == 'apl180' || $source == 'apall' || $source == 'ap') {
                $book->addRow(['No.of Audit(s)    : ' . $count]);
                $book->addRow(['Avg. Audit Score    : ' . $outputScore['avgAuditScore']]);

                $book->addRow(['Level 0(Below 40) : ' . $outputScore['levelZeroCount']]);
                $book->addRow(['Level 1(40-59)    : ' . $outputScore['levelOneCount']]);
                $book->addRow(['Level 2(60-79)    : ' . $outputScore['levelTwoCount']]);
                $book->addRow(['Level 3(80-89)    : ' . $outputScore['levelThreeCount']]);
                $book->addRow(['Level 4(90)       : ' . $outputScore['levelFourCount']]);
            }
            $book->close();
            $subject = '';
            $eventType = 'Export-' . ($headerRow[0] ?? 'Audits');
            $action = $username . ' has exported ' . ($headerRow[0] ?? 'Audits');
            $resourceName = 'Export-view-data-v6';
            $trackTable->addEventLog($subject, $eventType, $action, $resourceName);
            return $filename;
        } catch (\Exception $exc) {
            error_log("GENERATE-FACILITY-REPORT-EXCEL--" . $exc->getMessage());
            error_log($exc->getTraceAsString());

            return "";
        }
    }
}
