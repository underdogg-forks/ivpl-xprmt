<?php

if ( ! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

/*
 * InvoicePlane
 *
 * @author		InvoicePlane Developers & Contributors
 * @copyright	Copyright (c) 2012 - 2018 InvoicePlane.com
 * @license		https://invoiceplane.com/license.txt
 * @link		https://invoiceplane.com
 */

#[AllowDynamicProperties]
class Mdl_Services extends Response_Model
{
    public $table = 'ip_services';

    public $primary_key = 'ip_services.service_id';

    public function default_select()
    {
        $this->db->select('SQL_CALC_FOUND_ROWS *', false);
    }

    public function default_order_by()
    {
        $this->db->order_by('ip_services.service_name');
    }

    /**
     * @return array
     */
    public function validation_rules()
    {
        return [
            'service_name' => [
                'field' => 'service_name',
                'label' => trans('name'),
                'rules' => 'required',
            ],
        ];
    }
}
