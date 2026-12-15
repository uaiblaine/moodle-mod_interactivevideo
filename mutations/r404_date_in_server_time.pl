# r404_date_in_server_time: Print the removal's date in the server's time, not the viewer's.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~userdate($since, get_string('strftimedatefullshort', 'langconfig'))~;
    $to = q~gmdate('d/m/y', $since)~;
}
s/\Q$from\E/$to/;
