# SA_get_item_capability_only: get_item asks the capability alone.
# The pattern stops at the next case, so it can only change the action it names.
s/(\n    case 'get_item':(?:(?!\n    case ').)*?)\\mod_interactivevideo\\local\\coursestaff::require_staff\(\$modulecontext, 'mod\/interactivevideo:edit'\)/$1require_capability('mod\/interactivevideo:edit', \$modulecontext)/s;
