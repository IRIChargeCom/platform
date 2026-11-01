<?php
namespace WP_Arvan;
use WP_Arvan\CDN\Domain_Info;
use WP_Arvan\API\HTTP\Request_Arvan;

$domain= Helper::get_site_domain();
if(isset($_POST['troubleshoot'])){
    $errors= Request_Arvan::post("domains/$domain/troubleshoots",json_encode([]));
}
$errors= Request_Arvan::get("domains/$domain/troubleshoots/latest");
?>
<div class="wrap ar-wrap">
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/header.php' ) ?>
    <br>
    <div class="arvan-wrapper">
        <div class="arvan-wrapper-card">
            <div class="ar-troubleshoot">
                <header class="troubleshoot-header">
                    <div class="me-16">
                        <h1 class="troubleshoot-title mb-8"><?php  esc_html_e( 'Troubleshooting', 'arvancloud-cdn' ) ?></h1>
                        <p class="font-14 font-weight-medium m-0"><?php  esc_html_e( 'Using the troubleshooting service, you can check various parameters related to your service and traffic, and you will be notified if there is a problem. This service checks several parts of the website connection and creates an optimal and secure connection.', 'arvancloud-cdn' ) ?></p>
                    </div>
                    <form method="POST">
                    <button class="troubleshoot-reload btn btn--primary btn--medium" style="padding: 10px;" name="troubleshoot"><?php  esc_html_e( 'Restart', 'arvancloud-cdn' ) ?></button>
                    </form>
                </header>
                <div class="troubleshoot-content">
                    <h2><?php  esc_html_e( 'The Last Troubleshooting Report', 'arvancloud-cdn' ) ?> (<bdi><?php echo str_replace('T',' ',substr($errors['created_at'],0,19)); ?></bdi>)</h2>
                    <?php
                    if(!empty($errors) and $errors['status_code']==200){
                        foreach($errors['details'] as $error){
                            switch($error['status']){
                                case 'troubled':$color='danger';break;
                                case 'safe':$color='success';break;
                                case 'warning':$color='warning';break;
                            }
                            echo '
                            <div class="ar-card ar-accordion troubleshoot-accordion">
                                <div class="ar-accordion__toggle troubleshoot-accorion__toggle">
                                    <div class="ar-accordion__title">'.$error['id'].'</div>
                                    <span class="status-badge status-badge--'.$color.'">'.$error['status'].'</span>
                                </div>
                                <div class="ar-accordion__content troubleshoot-accorion__content">
                                    <p class="font-14 font-weight-medium mb-8"> </p>
                                    <div class="alert alert--'.$color.'">'.(empty($error['details'])?$error['id']:$error['details']).'</div>
                                </div>
                            </div>';
                        }
                    }
                    ?>
                </div>
            </div>
        </div>
    </div>
    <br>
    <?php require_once( ACCDN_PLUGIN_ROOT . 'admin/views/components/footer.php' ); ?>
</div>