# RFL_sortable_unfiltered: The page is told it may sort by every report field.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            \mod_interactivevideo\local\report_field_visibility::filter(
                \mod_interactivevideo\local\report_rows::report_fields(),
                $context
            )~;
    $to = q~            \mod_interactivevideo\local\report_rows::report_fields()~;
}
s/\Q$from\E/$to/;
