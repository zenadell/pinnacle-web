<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ReportExport;
use App\Http\Controllers\Controller;
use App\Models\Payout;
use App\Models\PayoutMethod;
use App\Models\Transaction;
use App\Models\User;
use App\Traits\Notify;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Yajra\DataTables\Facades\DataTables;

class PayoutLogController extends Controller
{
    use Notify;

    public function index()
    {
        $payoutRecord = \Cache::get('payoutRecord');
        if (!$payoutRecord) {
            $payoutRecord = Payout::selectRaw('COUNT(id) AS totalWithdrawLog')
                ->selectRaw('COUNT(CASE WHEN status = 1 THEN id END) AS pendingWithdraw')
                ->selectRaw('(COUNT(CASE WHEN status = 1 THEN id END) / COUNT(id)) * 100 AS pendingWithdrawPercentage')
                ->selectRaw('COUNT(CASE WHEN status = 2 THEN id END) AS successWithdraw')
                ->selectRaw('(COUNT(CASE WHEN status = 2 THEN id END) / COUNT(id)) * 100 AS successWithdrawPercentage')
                ->selectRaw('COUNT(CASE WHEN status = 3 THEN id END) AS cancelWithdraw')
                ->selectRaw('(COUNT(CASE WHEN status = 3 THEN id END) / COUNT(id)) * 100 AS cancelWithdrawPercentage')
                ->get()
                ->toArray();
            \Cache::put('payoutRecord', $payoutRecord);
        }

        $data['methods'] = PayoutMethod::where('is_active', 1)->orderBy('id', 'asc')->get();
        return view('admin.payout.logs', $data, compact('payoutRecord'));
    }

    public function search(Request $request)
    {
        $filterTransactionId = $request->filterTransactionID;
        $filterStatus = $request->filterStatus;
        $filterMethod = $request->filterMethod;
        $basicControl = basicControl();
        $search = $request->search['value'];

        $filterDate = explode('-', $request->filterDate);
        $startDate = $filterDate[0];
        $endDate = isset($filterDate[1]) ? trim($filterDate[1]) : null;

        $payout = Payout::query()->with(['user:id,username,firstname,lastname,image,image_driver', 'method:id,name,logo,driver'])
            ->whereHas('user')
            ->whereHas('method')
            ->orderBy('id', 'desc')
            ->where('status', '!=', 0)
            ->orderBy('id', 'desc')
            ->when(!empty($search), function ($query) use ($search) {
                return $query->where('trx_id', 'LIKE', $search)
                    ->orWhereHas('user', function ($q) use ($search) {
                        $q->where('email', 'LIKE', "%$search%")
                            ->orWhere('username', 'LIKE', "%$search%");
                    });
            })
            ->when(!empty($filterTransactionId), function ($query) use ($filterTransactionId) {
                return $query->where('trx_id', $filterTransactionId);
            })
            ->when(isset($filterStatus), function ($query) use ($filterStatus) {
                if ($filterStatus == "all") {
                    return $query->where('status', '!=', null);
                }
                return $query->where('status', $filterStatus);
            })
            ->when(isset($filterMethod), function ($query) use ($filterMethod) {
                return $query->whereHas('method', function ($subQuery) use ($filterMethod) {
                    if ($filterMethod == "all") {
                        $subQuery->where('id', '!=', null);
                    } else {
                        $subQuery->where('id', $filterMethod);
                    }
                });
            })
            ->when(!empty($request->filterDate) && $endDate == null, function ($query) use ($startDate) {
                $startDate = Carbon::createFromFormat('d/m/Y', trim($startDate));
                $query->whereDate('created_at', $startDate);
            })
            ->when(!empty($request->filterDate) && $endDate != null, function ($query) use ($startDate, $endDate) {
                $startDate = Carbon::createFromFormat('d/m/Y', trim($startDate));
                $endDate = Carbon::createFromFormat('d/m/Y', trim($endDate));
                $query->whereBetween('created_at', [$startDate, $endDate]);
            });

        return DataTables::of($payout)
            ->addColumn('no', function ($item) {
                return ' <input type="checkbox" id="chk-' . $item->id . '"
                                       class="form-check-input row-tic tic-check" name="check" value="' . $item->id . '"
                                       data-id="' . $item->id . '">';

            })
            ->addColumn('name', function ($item) {
                $url = route("admin.user.edit", optional($item->user)->id);
                return '<a class="d-flex align-items-center me-2" href="' . $url . '">
                                <div class="flex-shrink-0">
                                  ' . optional($item->user)->profilePicture() . '
                                </div>
                                <div class="flex-grow-1 ms-3">
                                  <h5 class="text-hover-primary mb-0">' . optional($item->user)->firstname . ' ' . optional($item->user)->lastname . '</h5>
                                  <span class="fs-6 text-body">@' . optional($item->user)->username . '</span>
                                </div>
                              </a>';
            })
            ->addColumn('trx', function ($item) {
                return $item->trx_id;
            })
            ->addColumn('method', function ($item) {

                return '<a class="d-flex align-items-center me-2 cursor-unset" href="javascript:void(0)">
                                <div class="flex-shrink-0">
                                  ' . $item->picture() . '
                                </div>
                                <div class="flex-grow-1 ms-3">
                                  <h5 class="text-hover-primary mb-0">' . optional($item->method)->name . '</h5>
                                </div>
                              </a>';
            })
            ->addColumn('amount', function ($item) {
                $statusClass = $item->getStatusClass();
                return "<h6 class='mb-0 $statusClass '>" . fractionNumber(getAmount($item->amount)). ' ' . $item->payout_currency_code . "</h6>";

            })
            ->addColumn('charge', function ($item) {
                return "<span class='text-danger'>".getAmount($item->charge) . ' ' . $item->payout_currency_code."</span>";
            })
            ->addColumn('net amount', function ($item) {
                return "<h6>".currencyPosition(getAmount($item->amount_in_base_currency))."</h6>";
            })
            ->addColumn('status', function ($item) {
                if ($item->status == 0) {
                    return '<span class="badge bg-soft-warning text-warning">' . trans('Pending') . '</span>';
                } else if ($item->status == 1) {
                    return '<span class="badge bg-soft-warning text-warning">' . trans('Pending') . '</span>';
                } else if ($item->status == 2) {
                    return '<span class="badge bg-soft-success text-success">' . trans('Successful') . '</span>';
                } else if ($item->status == 3) {
                    return '<span class="badge bg-soft-danger text-danger">' . trans('Cancel') . '</span>';
                }
            })
            ->addColumn('date', function ($item) {
                return dateTime($item->created_at, 'd M Y h:i A');
            })
            ->addColumn('action', function ($item) use ($basicControl) {


                $details = null;
                if ($item->information) {
                    $details = [];
                    foreach ($item->information as $k => $v) {
                        if ($v->type == "file") {
                            $details[kebab2Title($k)] = [
                                'type' => $v->type,
                                'field_name' => $v->field_name,
                                'field_value' => getFile(config('filesystems.default'), @$v->field_value ?? $v->field_name),
                            ];
                        } else {
                            $details[kebab2Title($k)] = [
                                'type' => $v->type,
                                'field_name' => $v->field_name,
                                'field_value' => @$v->field_value ?? $v->field_name
                            ];
                        }
                    }
                }

                $icon = $item->status == 1 && adminAccessRoute(config('role.withdraw.access.edit')) ? 'pencil' : 'eye';

                $statusColor = '';
                $statusText = '';
                if ($item->status == 0) {
                    $statusColor = 'badge bg-soft-warning text-warning';
                    $statusText = 'Pending';
                } else if ($item->status == 1) {
                    $statusColor = 'badge bg-soft-warning text-warning';
                    $statusText = 'Pending';
                } else if ($item->status == 2) {
                    $statusColor = 'badge bg-soft-success text-success';
                    $statusText = 'Success';
                } else if ($item->status == 3) {
                    $statusColor = 'badge bg-soft-danger text-danger';
                    $statusText = 'Cancel';
                }

                return "<button type='button' class='btn btn-white btn-sm edit_btn' data-bs-target='#accountInvoiceReceiptModal'
                data-id='$item->id'
                data-info='" . json_encode($details) . "'
                data-userid='" . optional($item->user)->id . "'
                data-sendername='" . optional($item->user)->firstname . ' ' . optional($item->user)->lastname . "'
                data-transactionid='$item->trx_id'
                data-feedback='$item->feedback'
                data-amount=' " . currencyPosition(getAmount($item->amount)) . "'
                data-method='" . optional($item->method)->name . "'
                data-gatewayimage='" . getFile(optional($item->method)->driver, optional($item->method)->image) . "'
                data-datepaid='" . dateTime($item->created_at, 'd M Y') . "'
                data-status='$item->status'
                data-status_color='$statusColor'
                data-status_text='$statusText'
                data-username='" . optional($item->user)->username . "'
                data-action='" . route('admin.payout.action', $item->id) . "'
                data-bs-toggle='modal'
                data-bs-target='#accountInvoiceReceiptModal'>  <i class='bi-$icon fill me-1'></i> </button>";
            })
            ->rawColumns(['no','name', 'amount', 'charge', 'method', 'net amount', 'status', 'action'])
            ->make(true);

    }


    public function action(Request $request, $id)
    {

        $this->validate($request, [
            'id' => 'required',
            'status' => ['required', Rule::in(['2', '3'])],
        ]);
        $payout = Payout::where('id', $request->id)->whereIn('status', [1])->with('user', 'method')->firstOrFail();


        if ($request->status == 3) {
            if (optional($payout->payoutMethod)->is_automatic == 1 && $payout->response_id) {
                return back()->with('warning', 'The provider is already processing this withdrawal. Confirm its status with the provider before changing it.');
            }
            $this->cancelPayout($request->id, $request->feedback);
            return back()->with('success', "Payment Rejected.");
        }

        if (optional($payout->payoutMethod)->is_automatic == 1) {
            $methodObj = 'App\\Services\\Payout\\' . optional($payout->payoutMethod)->code . '\\Card';
            if (!class_exists($methodObj)) {
                return back()->with('error', 'The payout provider is unavailable. The withdrawal remains pending.');
            }

            try {
                $data = $methodObj::payouts($payout);
            } catch (\Throwable $exception) {
                Log::error('Admin payout provider did not confirm a withdrawal.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                return back()->with('warning', 'The provider did not confirm this withdrawal. It remains pending for review.');
            }

            if (!is_array($data) || !isset($data['status'])) {
                return back()->with('warning', 'The provider did not confirm this withdrawal. It remains pending for review.');
            }

            if ($data['status'] === 'error') {
                try {
                    $this->cancelPayout($payout->id, $data['data'] ?? 'Provider rejected the payout.');
                    return back()->with('error', 'The provider rejected this withdrawal. The reserved balance has been returned.');
                } catch (\Throwable $exception) {
                    Log::critical('Admin payout rejection could not be refunded.', [
                        'payout_id' => $payout->id,
                        'exception' => $exception::class,
                    ]);
                    return back()->with('warning', 'This withdrawal needs support review. Do not retry it yet.');
                }
            }

            if ($data['status'] !== 'success') {
                return back()->with('warning', 'The provider did not confirm this withdrawal. It remains pending for review.');
            }
        }

        if (optional($payout->payoutMethod)->is_automatic == 0) {
            $payout = $this->recordPayoutApproval($payout->id, $request->feedback);
            $this->userNotify($payout);

        } else {
            if (optional($payout->payoutMethod)->code == 'coinbase' || optional($payout->payoutMethod)->code == 'perfectmoney') {
                $payout = $this->recordPayoutApproval($payout->id, $request->note);
                $this->userNotify($payout);
            } else {
                if (empty($data['response_id'])) {
                    return back()->with('warning', 'The provider accepted the withdrawal but returned no tracking ID. It remains pending for review.');
                }
                $payout->note = $request->feedback;
                $payout->response_id = $data['response_id'];
                $payout->save();
            }
        }

        return back()->with('success', 'Payment Confirmed');
    }

    public function multipleApproved(Request $request)
    {
        if ($request->strIds == null) {
            return response()->json(['error' => 'You do not select any data.']);
        }

        $errors = [];
        $processed = 0;
        $payouts = Payout::whereIn('id', (array) $request->strIds)
            ->where('status', 1)
            ->with('user', 'payoutMethod')
            ->get();

        foreach ($payouts as $payout) {
            try {
                $method = $payout->payoutMethod;
                if (!$method) {
                    throw new \DomainException('The payout method is unavailable.');
                }

                if ((int) $method->is_automatic === 1 && $payout->response_id) {
                    $errors[] = [
                        'id' => $payout->id,
                        'message' => 'The provider already has this payout. Its status remains pending confirmation.',
                    ];
                    continue;
                }

                if ((int) $method->is_automatic === 1) {
                    $methodClass = 'App\\Services\\Payout\\' . $method->code . '\\Card';
                    if (!class_exists($methodClass)) {
                        throw new \DomainException('The payout provider is not configured.');
                    }

                    $data = $methodClass::payouts($payout);
                    if (!$data) {
                        throw new \RuntimeException('The payout provider did not confirm the request. It remains pending review.');
                    }
                    if (($data['status'] ?? null) === 'error') {
                        $this->cancelPayout($payout->id, $data['data'] ?? 'Provider rejected the payout.');
                        $errors[] = ['id' => $payout->id, 'message' => 'The provider rejected this payout; the reserved balance was returned.'];
                        continue;
                    }

                    if (!in_array($method->code, ['coinbase', 'perfectmoney'], true)) {
                        if (empty($data['response_id'])) {
                            throw new \RuntimeException('Provider returned no payout tracking ID.');
                        }
                        $payout->response_id = $data['response_id'] ?? null;
                        $payout->save();
                        $processed++;
                        continue;
                    }
                }

                $payout = $this->recordPayoutApproval($payout->id);
                $this->userNotify($payout);
                $processed++;
            } catch (\Throwable $exception) {
                Log::error('Bulk payout approval did not complete.', [
                    'payout_id' => $payout->id,
                    'exception' => $exception::class,
                ]);
                $errors[] = [
                    'id' => $payout->id,
                    'message' => 'This payout was not confirmed. It remains available for review.',
                ];
            }
        }

        return response()->json([
            'success' => $processed,
            'errors' => $errors,
            'message' => $errors ? 'Some payouts need review.' : 'Payouts approved successfully.',
        ]);
    }

    public function cancelPayout($id, $feedback)
    {

        $payout = Payout::where('id', $id)->whereIn('status', [1])->with('user', 'method')->firstOrFail();

        if (!$payout) {
            return back()->with('error', 'Transaction not found');
        } elseif ($payout->status != 1) {
            return back()->with('error', 'Action not possible');
        }

        /* Add money from Sender Wallet */
        try {
            $payout = DB::transaction(function () use ($id, $feedback) {
                $payout = Payout::whereKey($id)->lockForUpdate()->firstOrFail();
                if ((int) $payout->status !== 1) {
                    throw new \DomainException('This withdrawal has already been processed.');
                }

                $wallet = $payout->wallet_type ?: 'balance';
                if (!in_array($wallet, ['balance', 'interest_balance'], true)) {
                    throw new \DomainException('The withdrawal wallet is invalid. Contact support.');
                }

                $user = User::whereKey($payout->user_id)->lockForUpdate()->firstOrFail();
                $user->{$wallet} = (float) $user->{$wallet} + (float) $payout->net_amount_in_base_currency;
                $user->save();

                $payout->feedback = $feedback;
                $payout->status = 3;
                $payout->save();

                return $payout->fresh(['user', 'method']);
            }, 3);
        } catch (\Throwable $exception) {
            Log::error('Payout cancellation and refund could not be completed.', [
                'payout_id' => $id,
                'exception' => $exception::class,
            ]);
            throw $exception;
        }

        $receivedUser = $payout->user;
        $params = [
            'sender' => $receivedUser->name,
            'amount' => getAmount($payout->amount+0),
            'currency' => $payout->payout_currency_code,
            'transaction' => $payout->trx_id,
        ];

        $action = [
            "link" => "#",
            "icon" => "fa fa-money-bill-alt text-white"
        ];
        $firebaseAction = "#";
        $this->sendMailSms($receivedUser, 'PAYOUT_CANCEL', $params);
        $this->userPushNotification($receivedUser, 'PAYOUT_CANCEL', $params, $action);
        $this->userFirebasePushNotification($receivedUser, 'PAYOUT_CANCEL', $params, $firebaseAction);

    }

    public function userNotify($payout)
    {
        $msg = [
            'username' => optional($payout->user)->username,
            'amount' => getAmount($payout->amount),
            'currency' => $payout->payout_currency_code,
            'gateway' => optional($payout->method)->name,
            'transaction' => $payout->trx_id,
        ];
        $action = [
            "link" => '#',
            "icon" => "fas fa-money-bill-alt text-white"
        ];
        $fireBaseAction = "#";
        $this->userPushNotification($payout->user, 'PAYOUT_APPROVED', $msg, $action);
        $this->userFirebasePushNotification($payout->user, 'PAYOUT_APPROVED', $msg, $fireBaseAction);
        $this->sendMailSms($payout->user, 'PAYOUT_APPROVED', [
            'gateway_name' => optional($payout->method)->name,
            'amount' => currencyPosition($payout->amount+0),
            'charge' => currencyPosition($payout->charge+0),
            'transaction' => $payout->trx_id,
            'feedback' => $payout->note,
        ]);
    }


    public function exportWithdraw(Request $request)
    {
        $payouts = Payout::whereIn('id',$request->payout_ids)->get()->map(function ($payout) {
            if ($payout->status == 0) {
                $status =  trans('Pending');
            } else if ($payout->status == 1) {
                $status =  trans('Pending');
            } else if ($payout->status == 2) {
                $status =  trans('Successful');
            } else if ($payout->status == 3) {
                $status =  trans('Cancel');
            }
            return [
                'ID' => $payout->id,
                'Transaction ID' => $payout->trx_id,
                'Username' => $payout->user->username,
                'Method' => optional($payout->method)->name,
                'Amount' => fractionNumber(getAmount($payout->amount)). ' ' . $payout->payout_currency_code,
                'Charge' => getAmount($payout->charge) . ' ' . $payout->payout_currency_code,
                'Payout Amount' => currencyPosition(getAmount($payout->amount_in_base_currency)),
                'Status' => $status,
                'Date' => dateTime($payout->created_at),
            ];
        })->toArray();
        $data = $payouts;

        $fileName = 'Withdraw Details.xlsx';
        $headers = array_keys($data[0]);
        if (empty($data)) {
            return;  // Prevent downloading if no data
        }
        $footer = $request->footer_data ?? null;
        $export = new ReportExport($data, $headers, $footer);
        return Excel::download($export, $fileName);
    }

    private function recordPayoutApproval(int $id, ?string $feedback = null): Payout
    {
        return DB::transaction(function () use ($id, $feedback) {
            $payout = Payout::whereKey($id)->lockForUpdate()->firstOrFail();
            if ((int) $payout->status !== 1) {
                throw new \DomainException('This withdrawal has already been processed.');
            }

            if (!$payout->transactional()->exists()) {
                $transaction = new Transaction();
                $transaction->user_id = $payout->user_id;
                $transaction->amount = $payout->amount_in_base_currency;
                $transaction->charge = $payout->charge_in_base_currency;
                $transaction->trx_type = '-';
                $transaction->trx_id = $payout->trx_id;
                $transaction->remarks = 'Withdraw ' . optional($payout->payoutMethod)->name;
                $payout->transactional()->save($transaction);
            }

            $payout->feedback = $feedback;
            $payout->status = 2;
            $payout->save();

            return $payout->fresh(['user', 'method']);
        }, 3);
    }

}
