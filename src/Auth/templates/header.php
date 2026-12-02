<?php
use App\Modules\Lang\Module as LangModule;
use App\Modules\Auth\Module as AuthModule;
use Colibri\App;

if (App::$domainKey === AuthModule::ProfileDomainKey) {
    ?>
    <title>Profile</title>
    <meta name="google" content="notranslate" />
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <?php
        $currentLanguage = LangModule::Instance()->current;
        if ($currentLanguage !== 'hy') {
    ?>
        <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Display:ital,wght@0,100..900;1,100..900&display=swap" rel="stylesheet">
    <?php
        } else {
    ?>
        <link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Armenian:wdth,wght@62.5..100,100..900&display=swap" rel="stylesheet">
    <?php
        }
    ?>
<?php
}
?>
