<?php

if (isset($_POST['xport']) && $_POST['xport'] == 'excel') {
    /* Excel object */
    $XLSX = new Spreadsheet();
    $data = new Model_Userreport;
    /* excel setting */
    $XLSX->set_active_sheet(0);

    $as = $XLSX->get_active_sheet();
    $as->setTitle('Request Sent Log');
    $as->getDefaultStyle()->getFont()->setSize(11);
    $as->getDefaultStyle()->getFont()->setName('Arial');
    $as->getDefaultColumnDimension()->setWidth(20);

    $sdate = !empty($post['sdate']) ? $post['sdate'] : '';
    $edate = !empty($post['edate']) ? $post['edate'] : '';
    $data1 = $data->no_request_send($post, 'false');
    $data1 = is_object($data1) ? $data1->as_array() : $data1;
    $breakdown = $data->no_request_send_type_breakdown($post, array_column($data1, 'user_id'));
    $data = array(
        'Users' => array(
            1 => array('Request Sent Log'),
            2 => array('Date From: ' . $sdate . ' To ' . $edate),
            3 => array('User Name', 'User Type', 'Designation', 'Region', 'Posting', 'Total Request', 'Request Types'),
        ),
    );
    $i = 4;
    foreach ($data1 as $item) {
        $user_name = ( isset($item['user_id']) ) ? Helpers_Utilities::get_user_name($item['user_id']) : 'NA';
        $user_role_name = ( isset($item['user_id']) ) ? Helpers_Utilities::get_user_role_name($item['user_id']) : 'N/A';
        $user_designation = ( isset($item['user_id']) ) ? Helpers_Utilities::get_user_job_title($item['user_id']) : 'NA';
        $user_region = (!empty($item['region_id']) ) ? Helpers_Utilities::get_region($item['region_id']) : 'Head Quarters';
        $user_posting = ( isset($item['posted']) ) ? Helpers_Profile::get_user_posting($item['posted']) : 'NA';
        $count = ( isset($item['count']) ) ? $item['count'] : 0;

        $types = array();
        if (!empty($breakdown[$item['user_id']])) {
            foreach ($breakdown[$item['user_id']] as $type) {
                $types[] = $type['type_name'] . ': ' . $type['count'];
            }
        }

        $data['Users'][$i] = array($user_name, $user_role_name, $user_designation, $user_region, $user_posting, $count, implode(', ', $types));
        $i++;
    }

    $XLSX->setData($data, 1);
    $XLSX->get_active_sheet()->mergeCells('A1:G1');
    $XLSX->get_active_sheet()->mergeCells('A2:G2');

    $name = 'ExcelReport';
    $doc = 'excel';
    $file = $XLSX->save(array('path' => 'dist/files/', 'name' => $name), $doc);
    exit();
}
