# SK04_update_instance_stores_raw: update_instance stores the posted addresses as they came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $moduleinstance->videourl = '';
    }

    foreach (['videourl', 'posterimage'] as $urlfield) {
        if (isset($moduleinstance->$urlfield)) {
            $moduleinstance->$urlfield = \\mod_interactivevideo\\local\\external_url::clean((string) $moduleinstance->$urlfield);
~;
    $to = q~        $moduleinstance->videourl = '';
    }

    foreach (['videourl', 'posterimage'] as $urlfield) {
        if (isset($moduleinstance->$urlfield)) {
~;
}
s/\Q$from\E/$to/;
