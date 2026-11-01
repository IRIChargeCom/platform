<?php
namespace Op\Models;

use WP_Filesystem_Direct;

class Session{
    public $_base_path;
    public $_file_system;
    public function __construct($_base_path = '')
    {
        if(!$_base_path)
        {
            $upload_dir   = wp_upload_dir();
            $_base_path =  $upload_dir['basedir'].'/openpos';
        }
        $this->_base_path = $_base_path;
        $this->_file_system = new WP_Filesystem_Direct(false);
        
    }
   
}