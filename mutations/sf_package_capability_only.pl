# SF_package_capability_only: bulk_upload_form asks the capability alone.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        \\mod_interactivevideo\\local\\coursestaff::require_staff(
            $this->get_context_for_dynamic_submission(),
            'mod/interactivevideo:edit'
        );~;
    $to = q~        require_capability('mod/interactivevideo:edit', $this->get_context_for_dynamic_submission());~;
}
s/\Q$from\E/$to/;
