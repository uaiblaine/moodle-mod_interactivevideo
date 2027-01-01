# RFG_export_unfiltered: The export carries every report field.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~report_field_visibility::filter($this->module->report_fields(), $this->context);~;
    $to0 = q~$this->module->report_fields();~;
}
s/\Q$from0\E/$to0/;
