<?php
namespace Op\Models;
class Register{
    public $_base_path;
    public $_post_type = '_op_register';
    public $_cashiers_meta_key = '_op_cashiers';
    public $_warehouse_meta_key = '_op_warehouse';
    public $_payment_guide_meta_key = '_op_payment_guide';
    public function __construct($base_path = '')
    {
        if(!$base_path)
        {
            $upload_dir   = wp_upload_dir();
            $base_path =  $upload_dir['basedir'].'/openpos';
        }
        $this->_base_path = $base_path;
    }
    
    
}