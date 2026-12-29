import type { Metadata } from 'next';
import { Inter, Playfair_Display } from 'next/font/google';
import Link from 'next/link';
import AuthNav from '../components/AuthNav';
import './globals.css';

const bodyFont = Inter({ subsets: ['latin'], variable: '--font-body' });
const displayFont = Playfair_Display({ subsets: ['latin'], variable: '--font-display' });

export const metadata: Metadata = {
  title: 'Hotel Reserve',
  description: 'Find and reserve your next stay.'
};

export default function RootLayout({
  children
}: Readonly<{
  children: React.ReactNode;
}>) {
  return (
    <html lang="en" className={`${bodyFont.variable} ${displayFont.variable}`}>
      <body>
        <div className="global-nav"><LinkHome /><AuthNav /></div>
        {children}
      </body>
    </html>
  );
}

function LinkHome() {
  return <Link className="global-nav__brand" href="/">Hotel Reserve</Link>;
}
