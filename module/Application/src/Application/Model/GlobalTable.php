<?php

namespace Application\Model;

use App\Db\DataTables;
use App\Upload\UploadedImage;
use Application\Service\CommonService;
use Doctrine\DBAL\Connection;

class GlobalTable
{
    private readonly Connection $db;

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    private function update(array $data, array $where): int
    {
        return $this->db->update('global_config', $data, $where);
    }

    public function fetchAllConfig($parameters)
    {
        /* Array of database columns which should be read and sent back to DataTables. Use a space where
         * you want to insert a non-database field (for example a counter or static image)
         */
        $aColumns = array('display_name', 'global_value');

        /*
         * SQL queries
         * Get data to display
         */
        [$search, $values] = DataTables::search($aColumns, $parameters);
        $where = $search !== '' ? " WHERE $search" : '';
        $order = DataTables::order($aColumns, $parameters);

        $rResult = $this->db->fetchAllAssociative(
            "SELECT * FROM global_config$where" . ($order !== '' ? " ORDER BY $order" : '') . DataTables::limit($parameters),
            $values
        );
        $iFilteredTotal = (int) $this->db->fetchOne("SELECT COUNT(*) FROM global_config$where", $values);

        /* Total data set length */
        $iTotal = (int) $this->db->fetchOne('SELECT COUNT(*) FROM global_config');


        $output = array(
            "sEcho" => (int) $parameters['sEcho'],
            "iTotalRecords" => $iTotal,
            "iTotalDisplayRecords" => $iFilteredTotal,
            "aaData" => array()
        );
        foreach ($rResult as $aRow) {
            $row = [];
            $row[] = CommonService::escapeHtml(ucwords($aRow['display_name']));
            $row[] = CommonService::escapeHtml($aRow['global_value']);
            $output['aaData'][] = $row;
        }
        return $output;
    }
    public function getGlobalConfig()
    {
        return $this->db->fetchAllKeyValue('SELECT global_name, global_value FROM global_config');
    }

    /**
     * Saves the image from the form field $name, logo or additional_logo, as
     * that logo. The file name is the field name and a random string.
     */
    private function saveLogo(string $name): void
    {
        if (empty($_FILES[$name]['name'])) {
            return;
        }
        $folder = CommonService::buildSafePath(UPLOAD_PATH, ['logo']);
        $fileName = $folder === false ? null : UploadedImage::save($_FILES[$name], $folder, $name . CommonService::generateRandomString(6));
        if ($fileName !== null) {
            $oldFileName = (string) $this->getGlobalValue($name);
            $this->update(['global_value' => $fileName], ['global_name' => $name]);
            if ($oldFileName !== '' && $oldFileName !== $fileName) {
                $this->deleteFile($folder, $oldFileName);
            }
        }
    }

    /**
     * Deletes the file named in the posted field $postField from $folder and
     * empties the setting $globalName. Does nothing if the field is empty or
     * the file is not there.
     */
    private function removeStoredFile(string $folder, string $postField, string $globalName): void
    {
        $postedName = trim((string) ($_POST[$postField] ?? ''));
        if ($postedName === '') {
            return;
        }
        $safeFolder = CommonService::buildSafePath($folder, []);
        if ($safeFolder !== false && $this->deleteFile($safeFolder, $postedName)) {
            $this->update(['global_value' => ''], ['global_name' => $globalName]);
        }
    }

    /**
     * Deletes the file $fileName from $folder. The name is cleaned first, so
     * it cannot point outside the folder. Returns true if a file was deleted.
     */
    private function deleteFile(string $folder, string $fileName): bool
    {
        $cleanedFileName = CommonService::cleanFileName($fileName);
        if ($cleanedFileName === '') {
            return false;
        }
        $filePath = $folder . DIRECTORY_SEPARATOR . $cleanedFileName;
        return is_file($filePath) && unlink($filePath);
    }

    public function updateConfigDetails($params)
    {
        $result = 0;
        $logoFolder = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo';
        $this->removeStoredFile($logoFolder, 'removedLogoImage', 'logo');
        $this->saveLogo('logo');

        $this->removeStoredFile($logoFolder, 'removedAdditionalLogoImage', 'additional_logo');
        $this->saveLogo('additional_logo');

        $this->removeStoredFile(CommonService::privateUploadFolder('template'), 'removedTempFile', 'template_file');

        if (isset($_FILES['template_file']['name']) && $_FILES['template_file']['name'] != "") {
            $extension = strtolower(pathinfo($_FILES['template_file']['name'], PATHINFO_EXTENSION));
            $string = CommonService::generateRandomString(6) . ".";
            $tempName = "template" . $string . $extension;
            $templateFolder = CommonService::privateUploadFolder('template');
            if (move_uploaded_file($_FILES["template_file"]["tmp_name"], $templateFolder . DIRECTORY_SEPARATOR . $tempName)) {
                $oldName = (string) $this->getGlobalValue('template_file');
                $this->update(array('global_value' => $tempName), array('global_name' => 'template_file'));
                if ($oldName !== '' && $oldName !== $tempName) {
                    $this->deleteFile($templateFolder, $oldName);
                }
            }
        }
        $out = '';
        foreach ($params as $fieldName => $fieldValue) {
            if (!in_array($fieldName, ['removedLogoImage', 'removedAdditionalLogoImage', 'removedTempFile', 'web_version'], true)) {
                $result = $this->update(array('global_value' => $fieldValue), array('global_name' => $fieldName));
            } elseif ($fieldName == 'web_version') {
                foreach ($fieldValue as $ver) {
                    $out = $ver . ',' . $out;
                }
                $verVal = substr($out, 0, -1);
                $this->update(array('global_value' => $verVal), array('global_name' => 'web_version'));
            }
        }
        return $result;
    }

    public function getGlobalValue($globalName)
    {
        $value = $this->db->fetchOne('SELECT global_value FROM global_config WHERE global_name = ?', [$globalName]);
        return $value === false ? null : $value;
    }
}
