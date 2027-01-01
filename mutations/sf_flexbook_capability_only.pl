# SF_flexbook_capability_only: flexbook_upload asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff(
            $this->get_context_for_dynamic_submission(),
            'mod/flexbook:addinstance'
        );~;
    $to = q~        require_capability('mod/flexbook:addinstance', $this->get_context_for_dynamic_submission());~;
}
s/\Q$from\E/$to/;
