# SK03_add_instance_stores_raw: add_instance stores the posted addresses as they came.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~    // Validation can be skipped by other routes, and both values reach href, src and style attributes.
    foreach (['videourl', 'posterimage'] as $urlfield) {
        if (isset($moduleinstance->$urlfield)) {
            $moduleinstance->$urlfield = \\mod_interactivevideo\\local\\external_url::clean((string) $moduleinstance->$urlfield);
~;
    $to = q~    // Validation can be skipped by other routes, and both values reach href, src and style attributes.
    foreach (['videourl', 'posterimage'] as $urlfield) {
        if (isset($moduleinstance->$urlfield)) {
~;
}
s/\Q$from\E/$to/;
