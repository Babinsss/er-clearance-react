import '../../../css/discharge_print.css';
import { formatSlipDate } from '@/utils/dischargeFormatters';

export default function FormBcsF02({ slip }) {
    const slipDate = formatSlipDate(slip?.slip_date);

    return (
        <article className="bcs-slip-sheet bcs-cadaver-sheet" data-form="RMH-BCS-F02">
            <table className="rmph-header bcs-cadaver-header">
                <tbody>
                    <tr>
                        <td className="logo-cell">
                            <img src="/images/capiz.jpg" alt="Province of Capiz Seal" />
                        </td>
                        <td className="title-cell">
                            <div className="title-top">Document Title:</div>
                            <div className="title-main">RELEASE OF CADAVER FORM</div>
                            <div className="title-docno">
                                Document No:&nbsp;&nbsp;&nbsp;RMH – BCS – F02
                            </div>
                        </td>
                        <td className="rev-cell">
                            <em>Rev<br />No</em>
                            <div className="bcs-rev-num">01</div>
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
                <div className="bcs-cadaver-top">
                    <div className="bcs-top-meta bcs-cadaver-meta">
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

                    <p className="bcs-release-sentence bcs-cadaver-sentence">
                        <span className="bcs-indent">Please release the cadaver of patient </span>
                        <span className="bcs-underline bcs-underline-cadaver-patient">
                            {(slip?.patient_name || '').toUpperCase()}
                        </span>{' '}
                        with Hospital No.:{' '}
                        <span className="bcs-underline bcs-underline-hosp">
                            {slip?.hospital_number || ''}
                        </span>
                        .
                    </p>

                    <div className="bcs-cadaver-clerk-row">
                        <div className="bcs-cadaver-clerk-sig">
                            <div className="bcs-sig-value">
                                {(slip?.billing_staff_name || '').toUpperCase()}
                            </div>
                            <div className="bcs-sig-caption">
                                Signature over Printed Name of Billing Clerk
                            </div>
                        </div>
                    </div>
                </div>

                {/* Middle 3-column grid: Nurse on Duty | Person/Family Claiming | IW Releasing */}
                <table className="bcs-cadaver-grid">
                    <tbody>
                        <tr>
                            <td className="bcs-cad-col-nurse">
                                <div className="bcs-cad-heading">
                                    <em>To be filled up by <strong>Nurse on Duty:</strong></em>
                                </div>
                                <div className="bcs-cad-line-row">
                                    <span>Date of Death:</span>
                                    <span className="bcs-cad-fill" />
                                </div>
                                <div className="bcs-cad-line-row">
                                    <span>Time of Death:</span>
                                    <span className="bcs-cad-fill" />
                                </div>
                                <div className="bcs-cad-bottom-sig">
                                    <div className="bcs-cad-sig-line" />
                                    <div className="bcs-cad-caption">Signature over Printed Name</div>
                                </div>
                            </td>

                            <td className="bcs-cad-col-family">
                                <div className="bcs-cad-heading">
                                    <em>To be filled up by the <strong>person or family claiming the cadaver:</strong></em>
                                </div>
                                <div className="bcs-cad-blank-group">
                                    <div className="bcs-cad-sig-line" />
                                    <div className="bcs-cad-caption">Printed Name</div>
                                </div>
                                <div className="bcs-cad-blank-group">
                                    <div className="bcs-cad-sig-line" />
                                    <div className="bcs-cad-caption">Signature</div>
                                </div>
                                <div className="bcs-cad-datetime-row">
                                    <span>Date: <span className="bcs-cad-dt-line" /></span>
                                    <span>Time: <span className="bcs-cad-dt-line" /></span>
                                </div>
                            </td>

                            <td className="bcs-cad-col-iw">
                                <div className="bcs-cad-heading">
                                    <em>To be filled up by <strong>IW releasing the cadaver:</strong></em>
                                </div>
                                <div className="bcs-cad-blank-group">
                                    <div className="bcs-cad-sig-line" />
                                    <div className="bcs-cad-caption">Printed Name</div>
                                </div>
                                <div className="bcs-cad-blank-group">
                                    <div className="bcs-cad-sig-line" />
                                    <div className="bcs-cad-caption">Signature</div>
                                </div>
                                <div className="bcs-cad-datetime-row">
                                    <span>Date: <span className="bcs-cad-dt-line" /></span>
                                    <span>Time: <span className="bcs-cad-dt-line" /></span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>

                {/* Bottom 2-column grid: Funeral Parlor | Security Personnel */}
                <table className="bcs-cadaver-grid bcs-cadaver-grid-bottom">
                    <tbody>
                        <tr>
                            <td className="bcs-cad-col-parlor">
                                <div className="bcs-cad-heading">
                                    <em>To be filled up by the <strong>Funeral Parlor claiming the cadaver:</strong></em>
                                </div>
                                <div className="bcs-cad-two-cols">
                                    <div>
                                        <div className="bcs-cad-sig-line" />
                                        <div className="bcs-cad-caption">Name of Funeral Parlor</div>
                                    </div>
                                    <div>
                                        <div className="bcs-cad-sig-line" />
                                        <div className="bcs-cad-caption">Name of Representative</div>
                                    </div>
                                </div>
                                <div className="bcs-cad-parlor-footer">
                                    <div className="bcs-cad-parlor-sig">
                                        <div className="bcs-cad-sig-line" />
                                        <div className="bcs-cad-caption">Signature</div>
                                    </div>
                                    <div className="bcs-cad-datetime-row bcs-cad-parlor-dt">
                                        <span>Date: <span className="bcs-cad-dt-line" /></span>
                                        <span>Time: <span className="bcs-cad-dt-line" /></span>
                                    </div>
                                </div>
                            </td>

                            <td className="bcs-cad-col-security">
                                <div className="bcs-cad-heading">
                                    <em>To be filled up by <strong>Security Personnel:</strong></em>
                                </div>
                                <div className="bcs-cad-sec-fields">
                                    <div className="bcs-cad-line-row">
                                        <span>Date of Release:</span>
                                        <span className="bcs-cad-fill" />
                                    </div>
                                    <div className="bcs-cad-line-row">
                                        <span>Time of Release:</span>
                                        <span className="bcs-cad-fill" />
                                    </div>
                                </div>
                                <div className="bcs-cad-bottom-sig bcs-cad-sec-sig">
                                    <div className="bcs-cad-sig-line" />
                                    <div className="bcs-cad-caption">Signature over Printed Name</div>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </article>
    );
}
