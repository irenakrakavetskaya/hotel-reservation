import Link from 'next/link';
import { notFound } from 'next/navigation';
import RoleToggles from '../../../components/admin/RoleToggles';
import { adminData } from '../../../lib/admin-data';
import { primaryRoleLabel, ROLE_FILTERS } from '../../../lib/roles';
import { getSession, isAdmin } from '../../../lib/session';

const PAGE_SIZE = 50;

export default async function AdminUsersPage({ searchParams }: { searchParams: Promise<{ search?: string; role?: string; page?: string }> }) {
  if (!isAdmin(await getSession())) notFound();
  const query = await searchParams;
  const search = query.search?.trim();
  const role = ROLE_FILTERS.find((filter) => filter.role === query.role)?.role;
  const page = Math.max(1, Math.trunc(Number(query.page)) || 1);
  // One extra row tells whether there is a next page.
  const rows = await adminData.users({ search, role, limit: PAGE_SIZE + 1, offset: (page - 1) * PAGE_SIZE });
  const users = rows.slice(0, PAGE_SIZE);
  const pageHref = (target: number) =>
    `/admin/users?${new URLSearchParams({ ...(search && { search }), ...(role && { role }), page: String(target) })}`;

  return (
    <main className="page-shell page-shell--compact">
      <header className="page-heading"><p className="eyebrow">Admin</p><h1>Users</h1>
        <p className="intro">Role changes apply the next time the user signs in.</p>
        <form className="admin-search" action="/admin/users" method="get">
          <label>Search by email<input type="search" name="search" defaultValue={search ?? ''} /></label>
          <label>Role
            <select name="role" key={role ?? ''} defaultValue={role ?? ''}>
              <option value="">All roles</option>
              {ROLE_FILTERS.map((filter) => <option key={filter.role} value={filter.role}>{filter.label}</option>)}
            </select>
          </label>
          <button type="submit">Search</button>
        </form>
      </header>
      {users.length === 0 ? <section className="empty-state"><h2>No users found.</h2></section> : (
        <table className="admin-table">
          <thead><tr><th>ID</th><th>Email</th><th>Role</th><th>Change roles</th></tr></thead>
          <tbody>
            {users.map((user) => (
              <tr key={user.id}>
                <td>{user.id}</td><td>{user.email}</td><td>{primaryRoleLabel(user.roles)}</td>
                <td><RoleToggles userId={user.id} email={user.email} roles={user.roles} /></td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
      {(page > 1 || rows.length > PAGE_SIZE) && (
        <nav className="admin-pagination" aria-label="Users pages">
          {page > 1 && <Link href={pageHref(page - 1)}>Previous</Link>}
          <span>Page {page}</span>
          {rows.length > PAGE_SIZE && <Link href={pageHref(page + 1)}>Next</Link>}
        </nav>
      )}
    </main>
  );
}
