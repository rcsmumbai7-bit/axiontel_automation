// Vector redraw of the AXIONTEL mark from the supplied logo PNG. public/logo-mark.svg is the same shape.
export function Mark({ className }: { className?: string }) {
  return (
    <svg viewBox="300 258 400 370" className={className} aria-hidden>
      <path fill="#C8E8FF" d="M310 617 455 351 485 407 398 569 592 617Z" />
      <path fill="#5CB4FB" d="M485 407 549 525 493 523 458 457Z" />
      <path fill="#223CFF" d="M500 268 690 617 463 541 589 544 470 324Z" />
    </svg>
  );
}
export function Brand({ light }: { light?: boolean }) {
  return (
    <span className="flex items-center gap-2.5">
      <Mark className="h-8 w-auto" />
      <span className="leading-tight">
        <span className={`block text-base font-extrabold italic tracking-wide ${light ? "text-white" : "text-ink"}`}>AXIONTEL</span>
        <span className={`block text-xs ${light ? "text-sky" : "text-mut"}`}>Automation</span>
      </span>
    </span>
  );
}
