import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../../core/api/api_client.dart';
import '../../core/constants/api_constants.dart';
import '../../core/constants/app_colors.dart';

/// Dedicated full-screen Card Details page shown BEFORE issuing a ride request
/// whenever Card / Authorize.Net is selected as the payment option.
/// Calls the backend pre-authorization endpoint and returns a verified
/// transaction_ref ONLY when payment authorization succeeds.
class CardDetailsScreen extends StatefulWidget {
  final double amount;
  final String currencySymbol;
  final String currencyCode;
  final String countryCode;
  final String gatewayLabel;
  final String? initialCardHolder;

  const CardDetailsScreen({
    super.key,
    required this.amount,
    required this.currencySymbol,
    required this.currencyCode,
    required this.countryCode,
    this.gatewayLabel = 'Authorize.Net (A Visa Solution)',
    this.initialCardHolder,
  });

  @override
  State<CardDetailsScreen> createState() => _CardDetailsScreenState();
}

class _CardDetailsScreenState extends State<CardDetailsScreen> {
  final _formKey = GlobalKey<FormState>();
  late final TextEditingController _holderCtrl;
  final TextEditingController _numberCtrl = TextEditingController();
  final TextEditingController _expiryCtrl = TextEditingController();
  final TextEditingController _cvvCtrl = TextEditingController();
  final TextEditingController _zipCtrl = TextEditingController();

  bool _isSubmitting = false;
  String? _errorMessage;

  @override
  void initState() {
    super.initState();
    _holderCtrl = TextEditingController(text: widget.initialCardHolder ?? '');
  }

  @override
  void dispose() {
    _holderCtrl.dispose();
    _numberCtrl.dispose();
    _expiryCtrl.dispose();
    _cvvCtrl.dispose();
    _zipCtrl.dispose();
    super.dispose();
  }

  String _formatCardNumber(String input) {
    final digits = input.replaceAll(RegExp(r'\D'), '');
    final buffer = StringBuffer();
    for (int i = 0; i < digits.length && i < 19; i++) {
      if (i > 0 && i % 4 == 0) buffer.write(' ');
      buffer.write(digits[i]);
    }
    return buffer.toString();
  }

  String _formatExpiry(String input) {
    final digits = input.replaceAll(RegExp(r'\D'), '');
    if (digits.length >= 3) {
      return '${digits.substring(0, 2)}/${digits.substring(2, digits.length.clamp(2, 4))}';
    }
    return digits;
  }

  bool _isValidExpiry(String value) {
    final parts = value.split('/');
    if (parts.length != 2) return false;
    final month = int.tryParse(parts[0]) ?? 0;
    final yrRaw = int.tryParse(parts[1]) ?? -1;
    if (month < 1 || month > 12 || yrRaw < 0) return false;
    final year = yrRaw < 100 ? 2000 + yrRaw : yrRaw;
    final now = DateTime.now();
    if (year < now.year) return false;
    if (year == now.year && month < now.month) return false;
    return true;
  }

  Future<void> _submitCardPayment() async {
    setState(() => _errorMessage = null);
    if (!_formKey.currentState!.validate()) return;

    final rawDigits = _numberCtrl.text.replaceAll(RegExp(r'\D'), '');
    final expiry = _expiryCtrl.text.trim();
    final cvv = _cvvCtrl.text.trim();
    final holder = _holderCtrl.text.trim();
    final zip = _zipCtrl.text.trim();

    setState(() => _isSubmitting = true);

    try {
      final res = await ApiClient().dio.post(
        ApiConstants.authorizenetPreAuth,
        data: {
          'amount': widget.amount,
          'currency': widget.currencyCode,
          'country': widget.countryCode,
          'card_number': rawDigits,
          'expiration_date': expiry,
          'card_code': cvv,
          'card_holder': holder,
          if (zip.isNotEmpty) 'billing_zip': zip,
        },
      );

      if (res.statusCode == 200 && res.data is Map && res.data['success'] == true) {
        final data = Map<String, dynamic>.from(res.data);
        if (!mounted) return;
        Navigator.pop(context, <String, String>{
          'card_last4': data['card_last4']?.toString() ?? rawDigits.substring(rawDigits.length - 4),
          'card_holder': holder,
          'tx_ref': data['transaction_ref']?.toString() ?? '',
          'transaction_id': data['transaction_id']?.toString() ?? '',
        });
        return;
      }

      setState(() {
        _errorMessage = (res.data is Map && res.data['message'] != null)
            ? res.data['message'].toString()
            : 'Card payment authorization failed. Please verify your card details.';
      });
    } on DioException catch (e) {
      final msg = (e.response?.data is Map && e.response?.data['message'] != null)
          ? e.response!.data['message'].toString()
          : 'Unable to authorize card right now. Please check your details and try again.';
      setState(() => _errorMessage = msg);
    } catch (e) {
      setState(() => _errorMessage = 'Card authorization error. Please try again.');
    } finally {
      if (mounted) {
        setState(() => _isSubmitting = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: AppColors.backgroundDark,
      appBar: AppBar(
        backgroundColor: AppColors.surfaceDark,
        elevation: 0,
        leading: IconButton(
          icon: const Icon(Icons.arrow_back_ios_new_rounded, color: AppColors.textLight, size: 20),
          onPressed: _isSubmitting ? null : () => Navigator.pop(context, null),
        ),
        title: const Text(
          'Card Details',
          style: TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 18),
        ),
      ),
      body: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(20),
          child: Form(
            key: _formKey,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                // Amount & Gateway Header Card
                Container(
                  padding: const EdgeInsets.all(18),
                  decoration: BoxDecoration(
                    gradient: const LinearGradient(
                      colors: [Color(0xFF1E293B), Color(0xFF0F172A)],
                      begin: Alignment.topLeft,
                      end: Alignment.bottomRight,
                    ),
                    borderRadius: BorderRadius.circular(18),
                    border: Border.all(color: AppColors.primary.withOpacity(0.35)),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Row(
                        children: [
                          Container(
                            padding: const EdgeInsets.all(8),
                            decoration: BoxDecoration(
                              color: AppColors.primary.withOpacity(0.18),
                              borderRadius: BorderRadius.circular(10),
                            ),
                            child: const Icon(Icons.credit_card_rounded, color: AppColors.primary, size: 22),
                          ),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  widget.gatewayLabel,
                                  style: const TextStyle(color: AppColors.textLight, fontWeight: FontWeight.w800, fontSize: 14),
                                ),
                                const SizedBox(height: 2),
                                const Text(
                                  'Complete card payment authorization before your ride request is issued.',
                                  style: TextStyle(color: AppColors.textMuted, fontSize: 11.5),
                                ),
                              ],
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 14),
                      Container(
                        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                        decoration: BoxDecoration(
                          color: Colors.black26,
                          borderRadius: BorderRadius.circular(12),
                          border: Border.all(color: Colors.white10),
                        ),
                        child: Row(
                          mainAxisAlignment: MainAxisAlignment.spaceBetween,
                          children: [
                            const Text(
                              'Estimated Ride Fare',
                              style: TextStyle(color: Colors.white70, fontSize: 13, fontWeight: FontWeight.w600),
                            ),
                            Text(
                              '${widget.currencySymbol} ${widget.amount.toStringAsFixed(0)}',
                              style: const TextStyle(color: AppColors.primary, fontSize: 20, fontWeight: FontWeight.w900),
                            ),
                          ],
                        ),
                      ),
                    ],
                  ),
                ),

                const SizedBox(height: 20),

                // Cardholder Name
                _buildFieldLabel('Cardholder Full Name'),
                const SizedBox(height: 6),
                TextFormField(
                  controller: _holderCtrl,
                  textCapitalization: TextCapitalization.words,
                  style: const TextStyle(color: Colors.white, fontSize: 15, fontWeight: FontWeight.w600),
                  decoration: _inputDecoration('e.g. Kwame Mensah', Icons.person_outline_rounded),
                  validator: (v) => (v == null || v.trim().length < 2) ? 'Enter the name on your card' : null,
                ),
                const SizedBox(height: 16),

                // Card Number
                _buildFieldLabel('Card Number'),
                const SizedBox(height: 6),
                TextFormField(
                  controller: _numberCtrl,
                  keyboardType: TextInputType.number,
                  inputFormatters: [
                    FilteringTextInputFormatter.allow(RegExp(r'[\d\s]')),
                    LengthLimitingTextInputFormatter(23),
                  ],
                  onChanged: (val) {
                    final formatted = _formatCardNumber(val);
                    if (formatted != val) {
                      _numberCtrl.value = TextEditingValue(
                        text: formatted,
                        selection: TextSelection.collapsed(offset: formatted.length),
                      );
                    }
                  },
                  style: const TextStyle(color: Colors.white, fontSize: 16, fontWeight: FontWeight.w700, letterSpacing: 1.4),
                  decoration: _inputDecoration('4532 •••• •••• ••••', Icons.credit_card_outlined),
                  validator: (v) {
                    final digits = (v ?? '').replaceAll(RegExp(r'\D'), '');
                    if (digits.length < 13 || digits.length > 19) {
                      return 'Enter a valid 13–19 digit card number';
                    }
                    return null;
                  },
                ),
                const SizedBox(height: 16),

                // Expiry & CVV Row
                Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          _buildFieldLabel('Expiry Date (MM/YY)'),
                          const SizedBox(height: 6),
                          TextFormField(
                            controller: _expiryCtrl,
                            keyboardType: TextInputType.number,
                            inputFormatters: [
                              FilteringTextInputFormatter.allow(RegExp(r'[\d/]')),
                              LengthLimitingTextInputFormatter(5),
                            ],
                            onChanged: (val) {
                              final formatted = _formatExpiry(val);
                              if (formatted != val) {
                                _expiryCtrl.value = TextEditingValue(
                                  text: formatted,
                                  selection: TextSelection.collapsed(offset: formatted.length),
                                );
                              }
                            },
                            style: const TextStyle(color: Colors.white, fontSize: 15, fontWeight: FontWeight.w600),
                            decoration: _inputDecoration('MM/YY', Icons.calendar_today_rounded),
                            validator: (v) => !_isValidExpiry((v ?? '').trim()) ? 'Valid MM/YY required' : null,
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          _buildFieldLabel('CVV / CVC'),
                          const SizedBox(height: 6),
                          TextFormField(
                            controller: _cvvCtrl,
                            keyboardType: TextInputType.number,
                            obscureText: true,
                            inputFormatters: [
                              FilteringTextInputFormatter.digitsOnly,
                              LengthLimitingTextInputFormatter(4),
                            ],
                            style: const TextStyle(color: Colors.white, fontSize: 15, fontWeight: FontWeight.w600),
                            decoration: _inputDecoration('123', Icons.lock_outline_rounded),
                            validator: (v) => (v == null || v.trim().length < 3) ? '3–4 digits' : null,
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 16),

                // Billing ZIP / Postal Code (Optional)
                _buildFieldLabel('Billing ZIP / Postal Code (Optional)'),
                const SizedBox(height: 6),
                TextFormField(
                  controller: _zipCtrl,
                  style: const TextStyle(color: Colors.white, fontSize: 15, fontWeight: FontWeight.w600),
                  decoration: _inputDecoration('e.g. 00233', Icons.location_on_outlined),
                ),

                if (_errorMessage != null) ...[
                  const SizedBox(height: 16),
                  Container(
                    padding: const EdgeInsets.all(12),
                    decoration: BoxDecoration(
                      color: AppColors.danger.withOpacity(0.15),
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(color: AppColors.danger.withOpacity(0.5)),
                    ),
                    child: Row(
                      children: [
                        const Icon(Icons.error_outline_rounded, color: AppColors.danger, size: 20),
                        const SizedBox(width: 10),
                        Expanded(
                          child: Text(
                            _errorMessage!,
                            style: const TextStyle(color: Color(0xFFFCA5A5), fontSize: 12.5, fontWeight: FontWeight.w600),
                          ),
                        ),
                      ],
                    ),
                  ),
                ],

                const SizedBox(height: 24),

                SizedBox(
                  height: 54,
                  child: ElevatedButton.icon(
                    onPressed: _isSubmitting ? null : _submitCardPayment,
                    style: ElevatedButton.styleFrom(
                      backgroundColor: AppColors.primary,
                      foregroundColor: Colors.black,
                      disabledBackgroundColor: AppColors.primary.withOpacity(0.45),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
                      elevation: 4,
                    ),
                    icon: _isSubmitting
                        ? const SizedBox(
                            width: 18,
                            height: 18,
                            child: CircularProgressIndicator(strokeWidth: 2.2, color: Colors.black),
                          )
                        : const Icon(Icons.lock_rounded, size: 19),
                    label: Text(
                      _isSubmitting
                          ? 'Authorizing Card...'
                          : 'Pay ${widget.currencySymbol} ${widget.amount.toStringAsFixed(0)} & Request Ride',
                      style: const TextStyle(fontWeight: FontWeight.w900, fontSize: 15),
                    ),
                  ),
                ),

                const SizedBox(height: 12),
                const Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Icon(Icons.verified_user_rounded, color: AppColors.success, size: 15),
                    SizedBox(width: 6),
                    Text(
                      '256-bit TLS Encrypted • Ride request only dispatched after approval',
                      style: TextStyle(color: AppColors.textMuted, fontSize: 11),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Widget _buildFieldLabel(String text) {
    return Text(
      text,
      style: const TextStyle(color: AppColors.textLight, fontSize: 12.5, fontWeight: FontWeight.w700),
    );
  }

  InputDecoration _inputDecoration(String hint, IconData icon) {
    return InputDecoration(
      hintText: hint,
      hintStyle: const TextStyle(color: Colors.white30, fontSize: 13.5, letterSpacing: 0),
      prefixIcon: Icon(icon, color: AppColors.textMuted, size: 20),
      filled: true,
      fillColor: AppColors.surfaceDark,
      contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 14),
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: const BorderSide(color: Colors.white12),
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: const BorderSide(color: Colors.white12),
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: const BorderSide(color: AppColors.primary, width: 1.5),
      ),
      errorBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(14),
        borderSide: const BorderSide(color: AppColors.danger),
      ),
    );
  }
}
