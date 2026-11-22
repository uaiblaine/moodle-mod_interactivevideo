# WI_details_unfinished_view_counts: A detail whose reportView says completed false reads as a completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (is_object($view) && property_exists($view, 'completed') && empty($view->completed)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
