'use client';

import { useEffect, useId, useRef } from 'react';

export type SummaryError = { fieldId: string; message: string };

type ErrorSummaryProps = {
  errors: SummaryError[];
  /** Changes on each failed submit, so focus returns to the summary. */
  attempt: number;
};

export default function ErrorSummary({ errors, attempt }: ErrorSummaryProps) {
  const ref = useRef<HTMLDivElement>(null);
  const titleId = useId();

  useEffect(() => {
    ref.current?.focus();
  }, [attempt]);

  // Stay mounted while empty, so an error that reappears while typing does not steal focus.
  if (errors.length === 0) return null;

  return (
    <div className="error-summary" ref={ref} role="alert" tabIndex={-1} aria-labelledby={titleId}>
      <p className="error-summary__title" id={titleId}>Please fix the following:</p>
      <ul>
        {errors.map(({ fieldId, message }) => (
          <li key={fieldId}>
            <a
              href={`#${fieldId}`}
              onClick={(event) => {
                event.preventDefault();
                document.getElementById(fieldId)?.focus();
              }}
            >
              {message}
            </a>
          </li>
        ))}
      </ul>
    </div>
  );
}
