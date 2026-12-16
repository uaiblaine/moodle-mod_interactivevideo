# S308_form_without_the_source.
BEGIN {
    $from = q~\mod_interactivevideo\local\videosource\dispatch::form_elements(~;
    $to = q~strlen('');
        (static function (...$unused) {})(~;
}
s/\Q$from\E/$to/;
