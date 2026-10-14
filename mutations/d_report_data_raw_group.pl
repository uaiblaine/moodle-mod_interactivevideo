# D_report_data_raw_group: The report data request filters on the posted group unchecked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $groupid = interactivevideo_util::resolve_report_group($cm, $modulecontext, required_param('groupid', PARAM_INT));~;
    $to = q~        $groupid = required_param('groupid', PARAM_INT);~;
}
s/\Q$from\E/$to/;
