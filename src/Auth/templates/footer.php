<?php
use App\Modules\Auth\Module as AuthModule;

if (AuthModule::Instance()->IsProfileHost()) {
    ?>
    <script>
        App.InitializeApplication(
            'auth-profile',
            1,
            Colibri.Web.Router.RouteOnHistory,
            Colibri.IO.Request.RequestEncodeTypeEncrypted,
            true,
            true,
            location.protocol + '//' + location.host,
            'en-US',
            'en-US',
            {
                code: 'USD',
                symbol: '$'
            }
        );
    </script>
<?php
}
?>
