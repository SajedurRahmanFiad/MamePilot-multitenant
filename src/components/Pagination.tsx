import React from 'react';
import { NumericInput } from '../../components';

interface Props {
  page: number;
  totalPages: number;
  onPageChange: (p: number) => void;
  pageSize: number;
  totalItems: number;
  itemLabel: string;
  disabled?: boolean;
}

const Pagination: React.FC<Props> = ({ page, totalPages, onPageChange, pageSize, totalItems, itemLabel, disabled }) => {
  const [input, setInput] = React.useState(String(page));
  const rangeStart = totalItems === 0 ? 0 : Math.min((page - 1) * pageSize + 1, totalItems);
  const rangeEnd = Math.min(page * pageSize, totalItems);

  React.useEffect(() => setInput(String(page)), [page]);

  const applyInput = () => {
    let p = parseInt(input || '1', 10) || 1;
    if (p < 1) p = 1;
    if (p > totalPages) p = totalPages;
    if (p !== page) onPageChange(p);
    setInput(String(p));
  };

  return (
    <div className="mt-4 flex w-full items-center justify-between gap-2 sm:w-auto">
      <div className="hidden text-sm text-gray-600 sm:block">
        {`Page ${page} of ${totalPages}`}
      </div>
      <div className="flex w-full flex-wrap items-center justify-between gap-x-2 gap-y-1 sm:w-auto sm:flex-nowrap sm:justify-end">
        <span className="min-w-0 flex-1 text-xs leading-4 text-gray-600 sm:hidden" aria-live="polite" aria-atomic="true">
          {`${rangeStart}-${rangeEnd} of ${totalItems} ${itemLabel}`}
        </span>
        <div className="hidden items-center gap-2 sm:flex">
          <button
            type="button"
            disabled={disabled || page <= 1}
            onClick={() => onPageChange(1)}
            className={`px-3 py-1 rounded-md font-bold focus:ring-2 focus:ring-offset-2 focus:ring-[var(--primary-medium,#3c5a82)] ${page <= 1 ? 'bg-gray-100 text-gray-400' : 'bg-white text-gray-700 border'}`}
          >
            «
          </button>
          <button
            type="button"
            disabled={disabled || page <= 1}
            onClick={() => onPageChange(Math.max(1, page - 1))}
            className={`px-3 py-1 rounded-md font-bold focus:ring-2 focus:ring-offset-2 focus:ring-[var(--primary-medium,#3c5a82)] ${page <= 1 ? 'bg-gray-100 text-gray-400' : 'bg-white text-gray-700 border'}`}
          >
            ‹
          </button>

          <NumericInput
            value={input || 1}
            onChange={(value) => {
              const nextPage = Math.max(1, Math.min(totalPages, value || 1));
              setInput(String(nextPage));
              if (nextPage !== page) onPageChange(nextPage);
            }}
            aria-label={`Page number, 1 to ${totalPages}`}
            inputMode="numeric"
            className="w-16 px-2 py-1 border rounded-md text-center text-sm focus:outline-none focus:ring-2 focus:ring-[var(--primary-medium,#3c5a82)]"
            allowDecimals={false}
          />

          <button
            type="button"
            disabled={disabled || page >= totalPages}
            onClick={() => onPageChange(Math.min(totalPages, page + 1))}
            className={`px-3 py-1 rounded-md font-bold focus:ring-2 focus:ring-offset-2 focus:ring-[var(--primary-medium,#3c5a82)] ${page >= totalPages ? 'bg-gray-100 text-gray-400' : 'bg-white text-gray-700 border'}`}
          >
            ›
          </button>
          <button
            type="button"
            disabled={disabled || page >= totalPages}
            onClick={() => onPageChange(totalPages)}
            className={`px-3 py-1 rounded-md font-bold focus:ring-2 focus:ring-offset-2 focus:ring-[var(--primary-medium,#3c5a82)] ${page >= totalPages ? 'bg-gray-100 text-gray-400' : 'bg-white text-gray-700 border'}`}
          >
            »
          </button>
        </div>
        <div className="flex shrink-0 items-center gap-2 sm:hidden">
          <button
            type="button"
            aria-label="Previous page"
            disabled={disabled || page <= 1}
            onClick={() => onPageChange(Math.max(1, page - 1))}
            className={`flex h-9 w-9 items-center justify-center rounded-md border font-bold focus:ring-2 focus:ring-offset-2 focus:ring-[var(--primary-medium,#3c5a82)] ${page <= 1 ? 'bg-gray-100 text-gray-400' : 'bg-white text-gray-700'}`}
          >
            ‹
          </button>
          <div className="flex shrink-0 items-center gap-1">
            <div className="w-12">
              <NumericInput
                value={input}
                onChange={(value) => setInput(value ? String(value) : '')}
                onBlur={applyInput}
                onKeyDown={(event) => {
                  if (event.key === 'Enter') {
                    event.preventDefault();
                    applyInput();
                    event.currentTarget.blur();
                  }
                }}
                aria-label={`Page number, 1 to ${totalPages}`}
                inputMode="numeric"
                disabled={disabled}
                className="h-9 w-full px-1 py-1 border rounded-md text-center text-sm font-medium tabular-nums focus:outline-none focus:ring-2 focus:ring-[var(--primary-medium,#3c5a82)]"
                allowDecimals={false}
              />
            </div>
            <span className="whitespace-nowrap text-sm font-medium tabular-nums text-gray-700" aria-hidden="true">
              / {totalPages}
            </span>
          </div>
          <button
            type="button"
            aria-label="Next page"
            disabled={disabled || page >= totalPages}
            onClick={() => onPageChange(Math.min(totalPages, page + 1))}
            className={`flex h-9 w-9 items-center justify-center rounded-md border font-bold focus:ring-2 focus:ring-offset-2 focus:ring-[var(--primary-medium,#3c5a82)] ${page >= totalPages ? 'bg-gray-100 text-gray-400' : 'bg-white text-gray-700'}`}
          >
            ›
          </button>
        </div>
      </div>
    </div>
  );
};

export default Pagination;
