import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import '../core/api/api_client.dart';
import '../core/constants/api_constants.dart';
import '../core/services/local_notification_service.dart';
import '../core/storage/token_storage.dart';

class AuthProvider extends ChangeNotifier {
  final Dio _dio = ApiClient().dio;

  bool _isLoading = false;
  bool _isAuthenticated = false;
  String? _token;
  String _role = 'customer'; // 'customer' or 'driver'
  String? _userName;
  String? _userEmail;
  int? _userId;
  String? _errorMessage;
  String? _referralCode;
  String? _referredBy;
  String? _avatarUrl;

  bool get isLoading => _isLoading;
  bool get isAuthenticated => _isAuthenticated;
  String? get token => _token;
  String get role => _role;
  String? get userName => _userName;
  String? get userEmail => _userEmail;
  int? get userId => _userId;
  String? get errorMessage => _errorMessage;
  String? get referralCode => _referralCode;
  String? get referredBy => _referredBy;
  String? get avatarUrl => _avatarUrl;

  void setAvatarUrl(String? url) {
    _avatarUrl = url;
    notifyListeners();
  }

  void setUserName(String? name) {
    _userName = name;
    notifyListeners();
  }

  bool get isDriver => _role == 'driver';

  Future<bool> loadSession() async {
    _token = await TokenStorage.getToken();
    _role = await TokenStorage.getRole() ?? 'customer';
    _userName = await TokenStorage.getUserName();
    _userEmail = await TokenStorage.getUserEmail();
    _referralCode = await TokenStorage.getReferralCode();
    _referredBy = await TokenStorage.getReferredBy();
    _avatarUrl = await TokenStorage.getAvatarUrl();
    final savedPassword = await TokenStorage.getSavedPassword();

    if (_token != null && _token!.isNotEmpty) {
      _isAuthenticated = true;
      notifyListeners();

      // Silent background sync
      try {
        final res = await _dio.get(ApiConstants.me);
        if (res.statusCode == 200 && res.data['success'] == true) {
          final u = res.data['user'];
          _userId = u['id'];
          _userName = u['name'];
          _userEmail = u['email'];
          _referralCode = u['referral_code']?.toString();
          _referredBy = u['referred_by']?.toString();
          _avatarUrl = u['avatar_url']?.toString();
          _role = res.data['role'] ?? _role;
          await TokenStorage.saveUserData(
            role: _role,
            name: _userName!,
            email: _userEmail!,
            password: savedPassword,
            referralCode: _referralCode,
            referredBy: _referredBy,
            avatarUrl: _avatarUrl,
          );
        }
      } catch (_) {
        if (_userEmail != null && savedPassword != null) {
          await login(_userEmail!, savedPassword);
        }
      }

      notifyListeners();
      LocalNotificationService.instance.registerFcmToken();
      return true;
    }

    // Auto-login with saved credentials if token is absent
    if (_userEmail != null && savedPassword != null) {
      final loggedIn = await login(_userEmail!, savedPassword);
      if (loggedIn) return true;
    }

    _isAuthenticated = false;
    notifyListeners();
    return false;
  }

  String _extractErrorMessage(dynamic data, String fallback) {
    if (data is Map) {
      if (data['message'] != null && data['message'].toString().isNotEmpty) {
        return data['message'].toString();
      }
      if (data['error'] != null && data['error'].toString().isNotEmpty) {
        return data['error'].toString();
      }
      if (data['errors'] != null && data['errors'] is Map) {
        final errors = data['errors'] as Map;
        if (errors.isNotEmpty) {
          final firstVal = errors.values.first;
          if (firstVal is List && firstVal.isNotEmpty) {
            return firstVal.first.toString();
          }
          return firstVal.toString();
        }
      }
    } else if (data is String && data.isNotEmpty && !data.contains('<!DOCTYPE html>')) {
      return data;
    }
    return fallback;
  }

  Future<bool> login(String email, String password) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final res = await _dio.post(ApiConstants.login, data: {
        'email': email.trim(),
        'password': password,
      });

      if (res.statusCode == 200 && res.data is Map && res.data['success'] == true) {
        _token = res.data['token'];
        final u = res.data['user'];
        _userId = u['id'];
        _userName = u['name'];
        _userEmail = u['email'];
        _referralCode = u['referral_code']?.toString();
        _referredBy = u['referred_by']?.toString();
        _avatarUrl = u['avatar_url']?.toString();
        _role = res.data['role'] ?? 'customer';
        _isAuthenticated = true;

        if (_token != null) {
          await TokenStorage.saveToken(_token!);
        }
        await TokenStorage.saveUserData(
          role: _role,
          name: _userName ?? 'User',
          email: _userEmail ?? email,
          password: password,
          referralCode: _referralCode,
          referredBy: _referredBy,
          avatarUrl: _avatarUrl,
        );

        _isLoading = false;
        notifyListeners();
        LocalNotificationService.instance.registerFcmToken();
        return true;
      } else {
        _errorMessage = _extractErrorMessage(res.data, 'Login failed. Please verify your credentials.');
      }
    } on DioException catch (e) {
      if (e.response?.statusCode == 401) {
        _errorMessage = 'Invalid email or password. Please try again or create an account.';
      } else if (e.response?.data != null) {
        _errorMessage = _extractErrorMessage(e.response!.data, 'Login failed. Please check your credentials.');
      } else if (e.type == DioExceptionType.connectionTimeout || e.type == DioExceptionType.receiveTimeout) {
        _errorMessage = 'Connection timed out. Please check your internet connection.';
      } else {
        _errorMessage = 'Unable to connect to server. Please try again.';
      }
    } catch (e) {
      _errorMessage = 'An unexpected error occurred. Please try again.';
    }

    _isLoading = false;
    notifyListeners();
    return false;
  }

  Future<bool> register({
    required String name,
    required String email,
    required String password,
    required String passwordConfirmation,
    required String role,
    String? referralCode,
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final payload = <String, dynamic>{
        'name': name.trim(),
        'email': email.trim(),
        'password': password,
        'password_confirmation': passwordConfirmation,
        'role': role,
      };
      if (referralCode != null && referralCode.trim().isNotEmpty) {
        payload['referral_code'] = referralCode.trim().toUpperCase();
      }

      final res = await _dio.post(ApiConstants.register, data: payload);

      if ((res.statusCode == 200 || res.statusCode == 201) && res.data is Map && res.data['success'] == true) {
        _token = res.data['token'];
        final u = res.data['user'];
        _userId = u['id'];
        _userName = u['name'];
        _userEmail = u['email'];
        _referralCode = u['referral_code']?.toString();
        _referredBy = u['referred_by']?.toString();
        _avatarUrl = u['avatar_url']?.toString();
        _role = res.data['role'] ?? role;
        _isAuthenticated = true;

        if (_token != null) {
          await TokenStorage.saveToken(_token!);
        }
        await TokenStorage.saveUserData(
          role: _role,
          name: _userName ?? name,
          email: _userEmail ?? email,
          password: password,
          referralCode: _referralCode,
          referredBy: _referredBy,
          avatarUrl: _avatarUrl,
        );

        _isLoading = false;
        notifyListeners();
        LocalNotificationService.instance.registerFcmToken();
        return true;
      } else {
        _errorMessage = _extractErrorMessage(res.data, 'Registration failed.');
      }
    } on DioException catch (e) {
      if (e.response?.data != null) {
        _errorMessage = _extractErrorMessage(e.response!.data, 'Registration failed. Please check inputs.');
      } else {
        _errorMessage = 'Unable to connect to server. Please try again.';
      }
    } catch (e) {
      _errorMessage = 'An unexpected error occurred.';
    }

    _isLoading = false;
    notifyListeners();
    return false;
  }

  Future<Map<String, dynamic>> sendPhoneOtp({
    required String phone,
    required String action, // 'login' or 'register'
    String? email,
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final payload = <String, dynamic>{
        'phone': phone.trim(),
        'action': action,
      };
      if (email != null && email.trim().isNotEmpty) {
        payload['email'] = email.trim().toLowerCase();
      }

      final res = await _dio.post(ApiConstants.sendOtp, data: payload);

      _isLoading = false;
      notifyListeners();

      if (res.data is Map) {
        return Map<String, dynamic>.from(res.data);
      }
      return {'success': true, 'message': 'OTP sent successfully'};
    } on DioException catch (e) {
      _isLoading = false;
      notifyListeners();

      if (e.response?.data is Map) {
        final data = Map<String, dynamic>.from(e.response!.data);
        _errorMessage = _extractErrorMessage(data, 'Failed to send OTP.');
        return data;
      }
      _errorMessage = 'Unable to contact server. Please try again.';
      return {'success': false, 'error': _errorMessage};
    } catch (e) {
      _isLoading = false;
      notifyListeners();
      _errorMessage = 'An error occurred while sending OTP.';
      return {'success': false, 'error': _errorMessage};
    }
  }

  Future<bool> verifyPhoneOtp({
    required String phone,
    required String otp,
    String? name,
    String? email,
    String? password,
    String role = 'customer',
    String? referralCode,
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final payload = <String, dynamic>{
        'phone': phone.trim(),
        'otp': otp.trim(),
      };
      if (name != null && name.isNotEmpty) payload['name'] = name.trim();
      if (email != null && email.isNotEmpty) payload['email'] = email.trim();
      if (password != null && password.isNotEmpty) payload['password'] = password;
      if (referralCode != null && referralCode.trim().isNotEmpty) {
        payload['referral_code'] = referralCode.trim().toUpperCase();
      }
      payload['role'] = role;

      final res = await _dio.post(ApiConstants.verifyOtp, data: payload);

      if (res.statusCode == 200 && res.data is Map && res.data['success'] == true) {
        _token = res.data['token'];
        final u = res.data['user'];
        if (u != null) {
          _userId = u['id'];
          _userName = u['name'];
          _userEmail = u['email'];
          _referralCode = u['referral_code']?.toString();
          _referredBy = u['referred_by']?.toString();
          _avatarUrl = u['avatar_url']?.toString();
        }
        _role = res.data['role'] ?? role;
        _isAuthenticated = true;

        if (_token != null) {
          await TokenStorage.saveToken(_token!);
        }
        await TokenStorage.saveUserData(
          role: _role,
          name: _userName ?? (name ?? 'Rider'),
          email: _userEmail ?? (email ?? phone),
          password: password ?? '',
          referralCode: _referralCode,
          referredBy: _referredBy,
          avatarUrl: _avatarUrl,
        );

        _isLoading = false;
        notifyListeners();
        LocalNotificationService.instance.registerFcmToken();
        return true;
      } else {
        _errorMessage = _extractErrorMessage(res.data, 'Verification failed. Please check the code.');
      }
    } on DioException catch (e) {
      if (e.response?.data != null) {
        _errorMessage = _extractErrorMessage(e.response!.data, 'Invalid OTP code.');
      } else {
        _errorMessage = 'Unable to connect to server. Please try again.';
      }
    } catch (e) {
      _errorMessage = 'An unexpected error occurred during verification.';
    }

    _isLoading = false;
    notifyListeners();
    return false;
  }

  Future<Map<String, dynamic>> sendEmailOtp({
    required String email,
    required String action, // 'login' or 'register'
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final res = await _dio.post(ApiConstants.sendOtp, data: {
        'email': email.trim().toLowerCase(),
        'action': action,
        'role': 'customer',
      });

      _isLoading = false;
      notifyListeners();

      if (res.data is Map) {
        return Map<String, dynamic>.from(res.data);
      }
      return {'success': true, 'message': 'Verification code sent to your email.'};
    } on DioException catch (e) {
      _isLoading = false;
      notifyListeners();

      if (e.response?.data is Map) {
        final data = Map<String, dynamic>.from(e.response!.data);
        _errorMessage = _extractErrorMessage(data, 'Failed to send email verification code.');
        return data;
      }
      _errorMessage = 'Unable to contact server. Please try again.';
      return {'success': false, 'error': _errorMessage};
    } catch (e) {
      _isLoading = false;
      notifyListeners();
      _errorMessage = 'An error occurred while sending email OTP.';
      return {'success': false, 'error': _errorMessage};
    }
  }

  Future<bool> verifyEmailOtp({
    required String email,
    required String otp,
    String? name,
    String? password,
    String role = 'customer',
    String? referralCode,
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final payload = <String, dynamic>{
        'email': email.trim().toLowerCase(),
        'otp': otp.trim(),
        'role': role,
      };
      if (name != null && name.isNotEmpty) payload['name'] = name.trim();
      if (password != null && password.isNotEmpty) payload['password'] = password;
      if (referralCode != null && referralCode.trim().isNotEmpty) {
        payload['referral_code'] = referralCode.trim().toUpperCase();
      }

      final res = await _dio.post(ApiConstants.verifyOtp, data: payload);

      if (res.statusCode == 200 && res.data is Map && res.data['success'] == true) {
        _token = res.data['token'];
        final u = res.data['user'];
        if (u != null) {
          _userId = u['id'];
          _userName = u['name'];
          _userEmail = u['email'];
          _referralCode = u['referral_code']?.toString();
          _referredBy = u['referred_by']?.toString();
          _avatarUrl = u['avatar_url']?.toString();
        }
        _role = res.data['role'] ?? role;
        _isAuthenticated = true;

        if (_token != null) {
          await TokenStorage.saveToken(_token!);
        }
        await TokenStorage.saveUserData(
          role: _role,
          name: _userName ?? (name ?? 'Rider'),
          email: _userEmail ?? email,
          password: password ?? '',
          referralCode: _referralCode,
          referredBy: _referredBy,
          avatarUrl: _avatarUrl,
        );

        _isLoading = false;
        notifyListeners();
        LocalNotificationService.instance.registerFcmToken();
        return true;
      } else {
        _errorMessage = _extractErrorMessage(res.data, 'Verification failed. Please check the code.');
      }
    } on DioException catch (e) {
      if (e.response?.data != null) {
        _errorMessage = _extractErrorMessage(e.response!.data, 'Invalid verification code.');
      } else {
        _errorMessage = 'Unable to connect to server. Please try again.';
      }
    } catch (e) {
      _errorMessage = 'An unexpected error occurred during email verification.';
    }

    _isLoading = false;
    notifyListeners();
    return false;
  }

  Future<Map<String, dynamic>> resetPassword({
    required String identifier,
    required String otp,
    required String newPassword,
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final payload = <String, dynamic>{
        'otp': otp.trim(),
        'password': newPassword,
        'password_confirmation': newPassword,
      };
      if (identifier.contains('@')) {
        payload['email'] = identifier.trim().toLowerCase();
      } else {
        payload['phone'] = identifier.trim();
      }

      final res = await _dio.post(ApiConstants.resetPassword, data: payload);
      _isLoading = false;
      notifyListeners();

      if (res.data is Map) {
        return Map<String, dynamic>.from(res.data);
      }
      return {'success': true, 'message': 'Password reset successfully!'};
    } on DioException catch (e) {
      _isLoading = false;
      notifyListeners();
      if (e.response?.data is Map) {
        final data = Map<String, dynamic>.from(e.response!.data);
        _errorMessage = _extractErrorMessage(data, 'Failed to reset password.');
        return data;
      }
      _errorMessage = 'Unable to connect to server. Please try again.';
      return {'success': false, 'message': _errorMessage};
    } catch (e) {
      _isLoading = false;
      notifyListeners();
      _errorMessage = 'An error occurred while resetting password.';
      return {'success': false, 'message': _errorMessage};
    }
  }

  Future<bool> loginWithGoogle({
    String? idToken,
    String? accessToken,
    String? email,
    String? name,
    String? googleId,
    String role = 'customer',
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final payload = <String, dynamic>{'role': role};
      if (idToken != null && idToken.isNotEmpty) payload['id_token'] = idToken;
      if (accessToken != null && accessToken.isNotEmpty) payload['access_token'] = accessToken;
      if (email != null && email.isNotEmpty) payload['email'] = email.trim().toLowerCase();
      if (name != null && name.isNotEmpty) payload['name'] = name.trim();
      if (googleId != null && googleId.isNotEmpty) payload['google_id'] = googleId;

      final res = await _dio.post(ApiConstants.googleAuth, data: payload);

      if (res.statusCode == 200 && res.data is Map && res.data['success'] == true) {
        _token = res.data['token'];
        final u = res.data['user'];
        if (u != null) {
          _userId = u['id'];
          _userName = u['name'];
          _userEmail = u['email'];
          _referralCode = u['referral_code']?.toString();
          _referredBy = u['referred_by']?.toString();
          _avatarUrl = u['avatar_url']?.toString();
        }
        _role = res.data['role'] ?? role;
        _isAuthenticated = true;

        if (_token != null) {
          await TokenStorage.saveToken(_token!);
        }
        await TokenStorage.saveUserData(
          role: _role,
          name: _userName ?? 'Rider',
          email: _userEmail ?? (email ?? 'rider@ridemycars.com'),
          referralCode: _referralCode,
          referredBy: _referredBy,
          avatarUrl: _avatarUrl,
        );

        _isLoading = false;
        notifyListeners();
        LocalNotificationService.instance.registerFcmToken();
        return true;
      } else {
        _errorMessage = _extractErrorMessage(res.data, 'Google sign-in failed.');
      }
    } on DioException catch (e) {
      if (e.response?.data != null) {
        _errorMessage = _extractErrorMessage(e.response!.data, 'Google sign-in error.');
      } else {
        _errorMessage = 'Unable to connect to server. Please try again.';
      }
    } catch (e) {
      _errorMessage = 'An unexpected error occurred during Google sign-in.';
    }

    _isLoading = false;
    notifyListeners();
    return false;
  }

  Future<bool> loginWithApple({
    String? idToken,
    String? appleId,
    String? email,
    String? name,
    String role = 'customer',
  }) async {
    _isLoading = true;
    _errorMessage = null;
    notifyListeners();

    try {
      final payload = <String, dynamic>{'role': role};
      if (idToken != null && idToken.isNotEmpty) payload['id_token'] = idToken;
      if (appleId != null && appleId.isNotEmpty) payload['apple_id'] = appleId;
      if (email != null && email.isNotEmpty) payload['email'] = email.trim().toLowerCase();
      if (name != null && name.isNotEmpty) payload['name'] = name.trim();

      final res = await _dio.post(ApiConstants.appleAuth, data: payload);

      if (res.statusCode == 200 && res.data is Map && res.data['success'] == true) {
        _token = res.data['token'];
        final u = res.data['user'];
        if (u != null) {
          _userId = u['id'];
          _userName = u['name'];
          _userEmail = u['email'];
          _referralCode = u['referral_code']?.toString();
          _referredBy = u['referred_by']?.toString();
          _avatarUrl = u['avatar_url']?.toString();
        }
        _role = res.data['role'] ?? role;
        _isAuthenticated = true;

        if (_token != null) {
          await TokenStorage.saveToken(_token!);
        }
        await TokenStorage.saveUserData(
          role: _role,
          name: _userName ?? 'Rider',
          email: _userEmail ?? (email ?? 'rider@ridemycars.com'),
          referralCode: _referralCode,
          referredBy: _referredBy,
          avatarUrl: _avatarUrl,
        );

        _isLoading = false;
        notifyListeners();
        LocalNotificationService.instance.registerFcmToken();
        return true;
      } else {
        _errorMessage = _extractErrorMessage(res.data, 'Apple sign-in failed.');
      }
    } on DioException catch (e) {
      if (e.response?.data != null) {
        _errorMessage = _extractErrorMessage(e.response!.data, 'Apple sign-in error.');
      } else {
        _errorMessage = 'Unable to connect to server. Please try again.';
      }
    } catch (e) {
      _errorMessage = 'An unexpected error occurred during Apple sign-in.';
    }

    _isLoading = false;
    notifyListeners();
    return false;
  }

  void switchRole(String newRole) {
    _role = newRole;
    if (_userName != null && _userEmail != null) {
      TokenStorage.saveUserData(role: _role, name: _userName!, email: _userEmail!);
    }
    notifyListeners();
  }

  Future<void> logout() async {
    final tokenToRevoke = _token;

    // Immediately clear in-memory authentication state
    _token = null;
    _userId = null;
    _userName = null;
    _userEmail = null;
    _referralCode = null;
    _referredBy = null;
    _avatarUrl = null;
    _isAuthenticated = false;
    _isLoading = false;

    // Wipe token and saved password from persistent storage
    try {
      await TokenStorage.clear();
    } catch (_) {}

    notifyListeners();

    // Revoke token on server with a 3-second timeout so logout never hangs
    if (tokenToRevoke != null && tokenToRevoke.isNotEmpty) {
      try {
        await _dio.post(
          ApiConstants.logout,
          options: Options(headers: {'Authorization': 'Bearer $tokenToRevoke'}),
        ).timeout(const Duration(seconds: 3));
      } catch (_) {}
    }
  }
}
