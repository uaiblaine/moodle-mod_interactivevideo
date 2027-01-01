# SA_quick_edit_capability_only: quick_edit_field asks the capability alone.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'quick_edit_field':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::require_staff\(\$modulecontext, 'mod\/interactivevideo:edit'\)/$1require_capability('mod\/interactivevideo:edit', \$modulecontext)/s;
