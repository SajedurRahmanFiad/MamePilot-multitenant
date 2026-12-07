import React from 'react';
import { Button } from './Button';

interface MobileTableEmptyStateProps {
  entityName: string;
  entityPlural: string;
  onCreate?: () => void;
  disabled?: boolean;
  className?: string;
}

const MobileTableEmptyState: React.FC<MobileTableEmptyStateProps> = ({
  entityName,
  entityPlural,
  onCreate,
  disabled = false,
  className = '',
}) => (
  <div className={`grid min-h-64 w-full place-items-center px-6 py-8 text-center ${className}`}>
    <div className="flex flex-col items-center">
      <p className="text-base font-semibold text-gray-900">No {entityPlural} yet</p>
      <p className="mt-2 max-w-sm text-sm text-gray-500">
        {entityPlural.charAt(0).toUpperCase() + entityPlural.slice(1)} will appear here once they are created
      </p>
      {onCreate && (
        <Button
          type="button"
          size="sm"
          onClick={onCreate}
          disabled={disabled}
          className="mt-5 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2"
        >
          Create first {entityName}
        </Button>
      )}
    </div>
  </div>
);

export default MobileTableEmptyState;
