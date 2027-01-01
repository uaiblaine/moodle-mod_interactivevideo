# RFN_export_case_sensitive: The export looks a custom field up by its exact spelling.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~profile_get_custom_field_data_by_shortname($shortname, false)~;
    $to = q~profile_get_custom_field_data_by_shortname($shortname)~;
}
s/\Q$from\E/$to/;
