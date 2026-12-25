import { TICKET_PROGRESS_LABELS } from '../../backend/resources/MiniCrm/js/format.js';
import './ticket-progress.css';

export function TicketProgress({stage, statusLabel}) {
  const path=['submitted','received','processing','done'];
  return <div className="ticket-progress" aria-label="Tiến độ yêu cầu">
    <div className="ticket-progress-heading"><span>Tiến độ</span><strong className={'ticket-progress-status '+(stage==='rejected'?'is-rejected':stage==='done'?'is-done':'')}>{statusLabel ?? TICKET_PROGRESS_LABELS[stage] ?? TICKET_PROGRESS_LABELS.unknown}</strong></div>
    {stage!=='rejected' && path.includes(stage) && <ol className="ticket-progress-steps">{path.map(step=><li key={step} aria-current={stage===step?'step':undefined}><span className="ticket-progress-dot"/><span>{TICKET_PROGRESS_LABELS[step]}</span></li>)}</ol>}
  </div>;
}
