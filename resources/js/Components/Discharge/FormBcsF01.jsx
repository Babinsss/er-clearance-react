import '../../../css/discharge_print.css';
import { formatSlipDate, formatTime12Hour } from '@/utils/dischargeFormatters';

function CheckboxBox({ checked }) {
    return (
        <span className={`bcs-checkbox${checked ? ' checked' : ''}`} aria-hidden="true">
            {checked ? '✓' : ''}
        </span>
    );
}

const DISPOSITION_OPTIONS = [
    'IMPROVED',
    'HAMA',
    'TRANSFERRED',
    'DIED',
    'ABSCONDED',
];

export default function FormBcsF01({ slip }) {
    const slipDate = formatSlipDate(slip?.slip_date);
    const billingDate = formatSlipDate(slip?.billing_discharge_date);
    const billingTime = formatTime12Hour(slip?.billing_discharge_time);
    const wardDate = formatSlipDate(slip?.ward_discharge_date);
    const wardTime = formatTime12Hour(slip?.ward_discharge_time);

    return (
        <article className="bcs-slip-sheet" data-form="RMH-BCS-F01">
            <table className="rmph-header">
                <tbody>
                    <tr>
                        <td className="logo-cell">
                            <img src="/images/capiz.jpg" alt="Province of Capiz Seal" />
                        </td>
                        <td className="title-cell">
                            <div className="title-top">Document Title:</div>
                            <div className="title-main">DISCHARGE SLIP</div>
                            <div className="title-docno">
                                Document No:&nbsp;&nbsp;&nbsp;RMH – BCS – F01
                            </div>
                        </td>
                        <td className="rev-cell">
                            <em>Rev No</em>
                            <br />
                            01
                        </td>
                        <td className="philhealth-cell">
                            <img src="/images/rmph.jpg" alt="RMPH Seal" />
                            <div className="philhealth-badge">
                                PHILHEALTH
                                <br />
                                ACCREDITED
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>

            <div className="bcs-body-box">
                <div className="bcs-top-meta">
                    <span className="bcs-slip-ref">
                        {slip?.slip_number ? `Control No: ${slip.slip_number}` : ''}
                    </span>
                    <span className="bcs-date-line">
                        Date:{' '}
                        <span className="bcs-underline bcs-underline-date">
                            {slipDate}
                        </span>
                    </span>
                </div>

                <div className="bcs-to-heading">TO: NURSE ON DUTY</div>

                <p className="bcs-release-sentence">
                    <span className="bcs-indent">Please release patient </span>
                    <span className="bcs-underline bcs-underline-patient">
                        {(slip?.patient_name || '').toUpperCase()}
                    </span>{' '}
                    with Hospital No.:{' '}
                    <span className="bcs-underline bcs-underline-hosp">
                        {slip?.hospital_number || ''}
                    </span>{' '}
                    who has been cleared of his/her account.
                </p>

                <div className="bcs-membership-row">
                    <div className="bcs-membership-block">
                        <div className="bcs-section-label">MEMBERSHIP:</div>
                        <div className="bcs-membership-grid">
                            <div className="bcs-check-item">
                                <CheckboxBox checked={Boolean(slip?.is_philhealth)} />
                                <span>PHILHEALTH</span>
                            </div>
                            <div className="bcs-check-item">
                                <CheckboxBox checked={Boolean(slip?.is_non_philhealth)} />
                                <span>NON-PHILHEALTH</span>
                            </div>
                            <div className="bcs-check-item">
                                <CheckboxBox checked={Boolean(slip?.is_member_dependent)} />
                                <span>MEMBER/DEPENDENT</span>
                            </div>
                            <div />
                            <div className="bcs-check-item">
                                <CheckboxBox checked={Boolean(slip?.is_indigent)} />
                                <span>INDIGENT</span>
                            </div>
                            <div />
                        </div>
                    </div>

                    <div className="bcs-billing-top-sig">
                        <div className="bcs-sig-value">
                            {(slip?.billing_staff_name || '').toUpperCase()}
                        </div>
                        <div className="bcs-sig-caption">
                            Signature over Printed Name
                            <br />
                            Billing and Claims Section
                        </div>
                    </div>
                </div>

                <table className="bcs-bottom-grid">
                    <tbody>
                        <tr>
                            <td className="bcs-col-disposition">
                                <div className="bcs-section-label">DISPOSITION:</div>
                                <div className="bcs-disposition-list">
                                    {DISPOSITION_OPTIONS.map((opt) => (
                                        <div key={opt} className="bcs-check-item">
                                            <CheckboxBox checked={slip?.disposition === opt} />
                                            <span>{opt}</span>
                                        </div>
                                    ))}
                                </div>
                            </td>
                            <td className="bcs-col-nurse">
                                <div className="bcs-col-heading">To be filled up by Nurse on Duty:</div>
                                <div className="bcs-field-line">
                                    <span>Date of Discharge: </span>
                                    <span className="bcs-underline bcs-underline-sm">{wardDate}</span>
                                </div>
                                <div className="bcs-field-line">
                                    <span>Time of Discharge from The Ward:</span>
                                </div>
                                <div className="bcs-field-line">
                                    <span className="bcs-underline bcs-underline-md">{wardTime}</span>
                                </div>
                                <div className="bcs-col-sig">
                                    <div className="bcs-sig-value">
                                        {(slip?.nurse_staff_name || '').toUpperCase()}
                                    </div>
                                    <div className="bcs-sig-caption">Signature over Printed Name</div>
                                </div>
                            </td>
                            <td className="bcs-col-billing">
                                <div className="bcs-col-heading">
                                    To be filled up by Billing and Claims Section:
                                </div>
                                <div className="bcs-field-line">
                                    <span>Date of Discharge: </span>
                                    <span className="bcs-underline bcs-underline-sm">{billingDate}</span>
                                </div>
                                <div className="bcs-field-line">
                                    <span>Time of Discharge: </span>
                                    <span className="bcs-underline bcs-underline-sm">{billingTime}</span>
                                </div>
                                <div className="bcs-col-sig">
                                    <div className="bcs-sig-value">
                                        {(slip?.billing_discharge_staff_name || '').toUpperCase()}
                                    </div>
                                    <div className="bcs-sig-caption">Signature over Printed Name</div>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </article>
    );
}
