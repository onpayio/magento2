# Changelog
All notable changes to this project will be documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]
- Show order confirmation when payment completes in a different browser
- Upgraded to PHP SDK 2.0
- Only cancel unpaid orders from the decline page, and store nothing from its request
- Reject callbacks signed with an empty window secret

## [1.0.6] - 2026-08-04
- Fix TypeError when throwing ValidatorException with string message
- Added unit tests for capture, refund, cancel and void
- Validate HMAC and session on payment decline
- Use checkout session for OnPay redirect order lookup

## [1.0.5] - 2026-06-11
- Added SECURITY.md
- Removed extra order text and added missing y
- Hide 1-click setup button when setup
- Added Apple Pay, Google Pay and Klarna as payment methods
- Remove unused isAutoCapture helper 

## [1.0.4] - 2024-10-16
- Added general platform that identifies the plugin with the API.
- Changed name of ReadOnly field to not occupy reserved named.
- Updated dependencies.
- Fixed token storage client id issue.
- Resolved race condition issue in return/callback.

## [1.0.3] - 2023-08-23
- Implemented payment creation through the API, instead of posting to payment window.