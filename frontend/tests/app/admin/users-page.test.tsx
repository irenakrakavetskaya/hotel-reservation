import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import AdminUsersPage from '../../../app/admin/users/page';

const { users } = vi.hoisted(() => ({ users: vi.fn() }));
vi.mock('../../../lib/admin-data', () => ({ adminData: { users } }));
vi.mock('../../../lib/session', () => ({ getSession: vi.fn(), isAdmin: () => true }));
vi.mock('next/navigation', () => ({ notFound: vi.fn(), useRouter: () => ({ refresh: vi.fn() }) }));

const account = (id: number, roles = ['ROLE_USER']) => ({ id, email: `user${id}@example.com`, roles });

async function renderPage(query: { search?: string; role?: string; page?: string }) {
  render(await AdminUsersPage({ searchParams: Promise.resolve(query) }));
}

beforeEach(() => users.mockReset().mockResolvedValue([]));

describe('admin users page', () => {
  it('ignores an unknown role and an invalid page', async () => {
    await renderPage({ role: 'ROLE_SUPER', page: '-3' });

    expect(users).toHaveBeenCalledWith({ search: undefined, role: undefined, limit: 51, offset: 0 });
    expect(screen.queryByRole('navigation', { name: 'Users pages' })).not.toBeInTheDocument();
  });

  it('requests the offset for a later page and links back with the filters', async () => {
    await renderPage({ search: 'user', role: 'ROLE_USER', page: '2' });

    expect(users).toHaveBeenCalledWith({ search: 'user', role: 'ROLE_USER', limit: 51, offset: 50 });
    expect(screen.getByRole('link', { name: 'Previous' })).toHaveAttribute('href', '/admin/users?search=user&role=ROLE_USER&page=1');
    expect(screen.queryByRole('link', { name: 'Next' })).not.toBeInTheDocument();
  });

  it('shows 50 of 51 rows and offers the next page', async () => {
    users.mockResolvedValue(Array.from({ length: 51 }, (_, index) => account(index + 1)));
    await renderPage({});

    expect(screen.getAllByRole('row')).toHaveLength(51); // header plus 50 accounts
    expect(screen.queryByText('user51@example.com')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Next' })).toHaveAttribute('href', '/admin/users?page=2');
  });

  it('labels each account with its most privileged role', async () => {
    users.mockResolvedValue([account(1), account(2, ['ROLE_STAFF', 'ROLE_MANAGER', 'ROLE_USER'])]);
    await renderPage({});

    const [, plain, manager] = screen.getAllByRole('row');
    expect(plain.querySelectorAll('td')[2]).toHaveTextContent('User');
    expect(manager.querySelectorAll('td')[2]).toHaveTextContent('Manager');
  });
});
