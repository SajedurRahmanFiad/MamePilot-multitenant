import React, { useRef, useState } from 'react';
import { Plus } from 'lucide-react';
import { theme } from '../theme';

interface MobileAction {
  label: string;
  onClick: () => void;
  icon?: React.ReactNode;
  variant?: 'primary' | 'danger';
}

interface MobileActionFabProps {
  label: string;
  actions: MobileAction[];
}

const MobileActionFab: React.FC<MobileActionFabProps> = ({ label, actions }) => {
  const [isOpen, setIsOpen] = useState(false);
  const triggerRef = useRef<HTMLButtonElement>(null);

  if (!actions.length) return null;

  const closeAndRun = (action: MobileAction) => {
    setIsOpen(false);
    action.onClick();
  };

  return (
    <div
      className="fixed bottom-6 right-6 z-50 sm:hidden"
      onKeyDown={(event) => {
        if (event.key === 'Escape') {
          setIsOpen(false);
          triggerRef.current?.focus();
        }
      }}
    >
      <button
        ref={triggerRef}
        type="button"
        aria-label={actions.length > 1 ? label : actions[0].label}
        aria-expanded={actions.length > 1 ? isOpen : undefined}
        aria-controls={actions.length > 1 && isOpen ? 'mobile-action-fab-menu' : undefined}
        title={actions.length > 1 ? label : actions[0].label}
        onClick={() => {
          if (actions.length === 1) actions[0].onClick();
          else setIsOpen((open) => !open);
        }}
        className={`flex h-14 w-14 items-center justify-center rounded-full text-white shadow-xl transition hover:${theme.colors.primary[700]} focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 active:scale-95 ${theme.colors.primary[600]}`}
      >
        <Plus size={24} aria-hidden="true" />
      </button>
      {actions.length > 1 && isOpen && (
        <div
          id="mobile-action-fab-menu"
          role="group"
          aria-label={label}
          className="absolute bottom-full right-0 mb-3 flex min-w-40 flex-col gap-2"
        >
          {actions.map((action) => {
            const isDestructive = action.variant === 'danger';
            return (
              <button
                key={action.label}
                type="button"
                onClick={() => closeAndRun(action)}
                className={`flex min-h-11 items-center gap-2 rounded-xl px-4 py-3 text-sm font-bold shadow-lg focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-[var(--primary-medium,#3c5a82)] focus-visible:ring-offset-2 ${
                  isDestructive
                    ? `${theme.colors.danger[600]} text-white`
                    : `${theme.colors.primary[600]} text-white`
                }`}
              >
                {action.icon}
                {action.label}
              </button>
            );
          })}
        </div>
      )}
    </div>
  );
};

export default MobileActionFab;
