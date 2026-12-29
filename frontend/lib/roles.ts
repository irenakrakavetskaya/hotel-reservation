// Ordered from least to most privileged.
export const ASSIGNABLE_ROLES = [
  { role: 'ROLE_STAFF', label: 'Staff' },
  { role: 'ROLE_MANAGER', label: 'Manager' },
  { role: 'ROLE_ADMIN', label: 'Admin' },
] as const;

export const ROLE_FILTERS = [{ role: 'ROLE_USER', label: 'User' }, ...ASSIGNABLE_ROLES] as const;

/** The most privileged role held; accounts without an elevated role are plain users. */
export function primaryRoleLabel(roles: string[]): string {
  return [...ASSIGNABLE_ROLES].reverse().find(({ role }) => roles.includes(role))?.label ?? 'User';
}
