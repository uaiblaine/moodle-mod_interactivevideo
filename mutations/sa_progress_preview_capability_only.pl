# SA_progress_preview_capability_only: get_progress grants preview on the capability alone.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'get_progress':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::is_staff\(\$modulecontext, 'mod\/interactivevideo:edit'\)/$1has_capability('mod\/interactivevideo:edit', \$modulecontext)/s;
