<?php

declare(strict_types=1);

namespace Provemark\C2paVerifier\Cose;

/**
 * Can this PHP verify ML-DSA? (SPEC-092 AC8.) ML-DSA needs OpenSSL 3.5 or later, and a PHP whose
 * `openssl_verify(..., 0)` asks for no digest: PHP 8.3 answers "Unknown digest algorithm" for every
 * signature, good or bad (step 566). So the answer is measured, not inferred from a version: one
 * known-good signature must verify as 1 and the same signature with one bit flipped as 0. Anything
 * else (false, −1, a key that cannot be read, both 1) is "cannot", and ML-DSA stays
 * `algorithm.unsupported`.
 *
 * The vector is this project's own: an ML-DSA-44 key made with the OpenSSL 4.1.0 CLI on 2026-12-04,
 * used for this one signature (`openssl pkeyutl -sign -rawin`, pure ML-DSA with an empty context)
 * and deleted. Only the public key and the signature are here.
 *
 * @internal SPEC-025: not part of the public API. It may change, move or be
 * removed in any release; the contract is the classes named in the README.
 */
final class MlDsa
{
    public const MESSAGE = 'C2PA Verifier: ML-DSA availability probe (SPEC-092 AC8)';

    /** SubjectPublicKeyInfo, DER, base64: SHA-256 7b4239d3…f90e297 (1,334 bytes). */
    public const PUBLIC_KEY = 'MIIFMjALBglghkgBZQMEAxEDggUhAJrOg5DT1s1EcGxd7opa3fyBtUHecMwu3UxgxskIx4pmuyoZz3kjubvC7tkhTsLqwn2Z'
        .'zb3zBdee3/ByJUzTzXTyA4Lb/BRiUK5vVSMeAPhep9aMLjaTbALos3cqsmLvP/bzaulFzhbK1Dx47/snf/GDwMpDBJk783D6'
        .'HeGWcvMudJAmktcNvFMbdQymUpDjdEXFvvNubGp+fNKLMPi/mqFUn4wi6Sn5O6YTCnVus4MqHR95z9QadnerTAASddQQnC+Z'
        .'MxdeRlsM8GMibycJvkl3do7KTQPz/YcYh4I/74c4bmakI/C/g+V/25sTa5leWAyHt2JbdoRwDsGUQyLQiu9WpK76HNfH6fwf'
        .'bbnocF5mLFYuQmCCMqd+rleYRmN2SaV0oNOZn14UfM0w0gMZZUR3ZGHRotGlo9bSQcpuC6Vs2zNRqPBvR5Vim0jd6mF+J+dm'
        .'oen/zhVk9vRU4nITIXatUKRrTrRZBVBdbitOWq/jysWZXfwvC8+Ds5TtYl8BSTEZL8Cs3m06/cVQicd7H58s8gVV8pA2Zzlk'
        .'iGzTD4u1yxf4lBZKqAiuA9YPWmNRCQTvFOczhcXKsEUyYzg8GLuJOlkNX7VvpNjD4vcbIGfUTY+zHu6ov/tuRj00vj9WU3Nq'
        .'hXZNqbvlfdHlmKboE97EmKZDPMl3+mQpmi/dZm3iJLN/dFbwWguMDE/Ejc423n1IFsMLZrSwTFsJKMWWZLC/kt5By+X9636G'
        .'7TMcueCizzG8cTyxGTPQzi2dcyfozVHShGo+Yx8nO1wKLi30BNnZxbzRVtT730m6C0YnOjZZixmf/wxe6K6O1x9qOaKZCyeM'
        .'LmfVtyxJVMKMgDl9gLyvbk8dvpIAVvh+HgmD8dQdebIBFbmyE+HpanHwXCvtFXw21BQ6Vieaz4pPbpD1ZMko89lqwzmDdHIH'
        .'HZ+qmm5LL/ZSYAwFb05JEMgs3YcIjNgCz9W6WRWipcULPuGe/rEmwzzBEr/042MDksLctI6ZdPNngZhVgW2J1zt3QWjzYaTy'
        .'bZoll+1J35FMNVatA641XTf6qQ9CCpFM8I9AR/mTVQrnzkVCaCHFVIoJ0TULMlGimbgqNCwy5J2KZWgQ1KJSFl+61/aMKN1Y'
        .'foJyzDGQEfOGszvnHhhOpC1DxQMYVLkMsSBqIh7An0p4MbhOJfOSPwou3MMEESlbF9PLUJS1/OcEQ2CfprJ/vKYLe/37Dg+W'
        .'4SJl3Et6xE1MHXY8zjAx/TVFv2XqhPK2m8U0d/oJBvOIni+KdBDYzDr6hY2/ysWs1TQi72YP+kSBU0ORm8eImEFhDT6K5gfh'
        .'EVddLZ9Y6uWNYL1QooZOJCMCF5uCKk3ASNOP2KTAmHVJ0CQSfpH/47MK+y1Da9ktzHOoXDR+XBndetD6nMMZOArQa3WPC25Z'
        .'oBj8UNqQ4vkMSmqQx+bILO+AEGhmuQBR3ONzAv0lL5Y4mSfYnjQl5DRfB9UYDRMS8Lyt1d5QVwLqXQhia2u4N8ZZ1cms2nVG'
        .'mFxl8mH/eJMNQAJHmjis62axz9cgFGULJdv4SVOz0zVFxDb/izF+EyVNmhGLiR9TeGnScs4t75RXht8XApuXAv/pgnhZf7zW'
        .'KORDjIzmgyHkz6SfkdyHTau9A3R4Td2jUPDjFZLnHkL3KJ2KdSva7gJ+Ops/k2T7/KtQBD3knaTT+b0IKUULhxCEfAgBfZi9'
        .'GcdjDGlbXLKp820Y7bU7SOD6+dIifqxImVGksbFzqHPVtpsraqk=';

    /** Signature over MESSAGE, base64: SHA-256 84f5cb4c…f9d65d4 (2,420 bytes). */
    public const SIGNATURE = 'KoUxmmQVPjfiRN42LCMvkgex+C+JHUPd/xqaa+8Hsey8tLe/N9SdI/QbLh8+V9SiOk1s8LZH/S3Zdh7EBrMADudgETZp7Lij'
        .'bjlkk7osORerD//b20dRqeWNnumpLxJcM5qHtsnd6WjN/wUSsCqDe1YNydN0UQ5S+kTnJspf7uwAto9x2w28mwVpFFReAr9u'
        .'nIPaHjdbu0Nx/V4KuVw/Gy4j5QO4fVB5yA9aRfy83ZEy75SILdkx0UlZIpChkJwZb/2cVIM2PJuPfWxLzVyP+xWe/ToyLC3I'
        .'1vtZnRi3GuhBOIYWX8YexCOLjD9DrAQIswrbZeB+gWPniHDLV89uqCxX9WyUIKviaQDTGEcamTXao+5Lbd/Y3Le2THxcjlQV'
        .'eJmVsyy20+u4u8G3t0lEojpcQnpQBwpfP0T9CKApK17/Uj7E9zKYnezRQDTx30VjQvp6QNkJMus2MeGoWjMghL8KX0vN3+o3'
        .'UOsILWwNG+Yx1wi8tiSOyr3cF3I1XmM/xs5J9pTQpRD9CYVGIFjuDcy0lKsVzBc5BTyVbudW0vOXKX08DQC/GtJUhoiOkXE7'
        .'/IIx2oRzhFjqdpLOkqPwrd+JxiUQMpIGtEgSdS6pC3TYzvghc07jE4N5iblMOWK5HonpmHh3Bd3yl4R7YMWo8lobPhGXE7DD'
        .'25iKwsYZy8OYQmri2rR8InMofbjbk6Zs8metfvi0FSqpTvHR6fIK0nBxw0fRuY19Y0lhe6Zt2N9IIYBDFhuJ9HpmTlexA+b1'
        .'DXJTiTJDGEkgf8GHrrl/wHXC8N5LxSqJw/JodCRy+oU5w6+kxbxxzf2qnoJVXEZgSz9DanmNSd1UXEgfz5MTw1gK3EJp9xlB'
        .'jnedvSTPP/nbW3193pm6i2T7qzul6JizyvoDX4ZT4iq3l9I7Zdbs/Kd57V3kF3Z4YRHDKfqOg7VTlv3wAaS7YUl2znXWNpvr'
        .'NTZwsHAdfQYSyzcskvElKoEZXb+3j8JCdXoygwK/kqcJYmCu406Ix6Q5IOlk4prSENdzH5JupR9ASGAVYiO2OfR9sehgLNxY'
        .'zV5+MwH0D9A2jBn40gCTf/VfFrdouiwOtObnz0rbRdeBSvECNzJzMaSZkswTU6m+fGbO2nsLFxSzUZ4n6/jIXDjkKn9GCOvJ'
        .'rd81YTmEqHA3Tg6xiGJBYvikRNznGlYpp/6YjgjHPD1iB0DsNmTlS/o6m3BuYq1731ZlwfoK4JQfsJLAcUqhflZDM9CAAo+P'
        .'CDuzxIzzKiyLZK1gmaNwd3qujavf7iBeNBnWTVP0rOYB6wlI3U/DLJe/PyL8adMCOsowmnYD/8IDMgp/2xb47Zp9DqSAfJhu'
        .'CIipIhEP6/azrWWTsN7Hh43WWM4k7Z7W7wwfFL5bu+/HhML0Bff2uNe2IkJl5F+aR02s6Qo3vP/gcAZ2o//6Ak1VDVjNnjks'
        .'1z/oxdZc/i6tYBMHob8UZnm1RaF5ir9VoSdJIQdodjP283a5nNHGPtSMRRosyikHTVlnmVLQw8xgES7dtXvu1IHkc2CgnxI3'
        .'GCrp8hiadJC9XcUF8fKmrpHmFUrtL5ZjUq1TJ9/HcceH9dERk3Jr8ft9sXd9jeUaBKdXW7wrJYOSlyHyT9kGeKf3QLg27afV'
        .'r3oqLfmKT4OVV8084QQ757cPqD+wRtewF5pW5IZXOSTC6Stn9RxsGB6PF4CNa2aKNGy9l+EHlQOXAAEDH63BzQqO8hy6DKEm'
        .'N379/NllakDV2R8WL4OIRcOgJZ38vkSNu4fwlNxpBSbE3HRKp8JmpM0LefPME3JMISGD0AKB9GlOkloLsgQbSm3BmvOv52Fk'
        .'zB+atECEHV3TgSKqCTsxdw4iaSX0t7cw6bgxlMaPpR15OnKvNjdz5JzsQPBZToh+qFeFWM8qh7I7lYt7baKWO4mBNre9er3L'
        .'3XzeRiNp+VjFGaZ305dOPYqasDqscuW8MHm+dB7iVkUvyguIEd1LjgWOp6LP2sZ2sgUbYWbxx8Vu+YeAdIA2tKKGI3aijWdg'
        .'z3E+HkKrnMRMRlaVwNQ+yE5nV9/ihiOqeSCnbym7VYIlDIEYAbHmxRMtdry9TSMtTGGQcXq7vLjYrvvtwUBRI+nQpYpgTgfk'
        .'CLpyYZaFO9FUx53PjKe0jjWdmzRklg+0pPERQTKU3drs6ru/NJHLyLK91aLu3e6a5NHtC3+/Bdw59k2wkWp5HuDRjzqvfUDN'
        .'5W/arrkyjlbiYjpP/isvkPfm5/agBE2nXGQq+x2iHYI3FjUpuDWzhLsNnAcvmnBHVHdwsu8Uy6WhMIwaK/wqElyDaRtHYThu'
        .'LiA3+3VFz3HP/02LwHg4CX/L8pwJeXLr2CaNLpl99NXNEkYu3dqSos0nQoavPNBCUkCeuKVw1uEHTj/+8jQXZbNGK/NKlqUX'
        .'NNCqMbEe/sqx6n5P0gONixRtpD7W17nopyijOwY1xJtKGWYUVqXIUxfdqd25f4ZxrOTRxspecnbxT856ovZoViCe2d4Nfu5M'
        .'0lQ3YgzTHWDjTpidJd0GrZ01ELn0KIVSBhY+NOgM9Ea6OP40FwVL1s5bzToLPbi90GT+Hb9AK/zcs37iZv3U579ZlaU9xqHA'
        .'cSjKdrC4CAr3KLM3MWg8FZ5MxEN9VZadwkuw2MypSL6FXaQ+GdSN6dtj70WBQUYmrRbZ6gGixQJEx31WIA3bAFAPQVCaq40v'
        .'L+eRk8ySuT+LRB8buyQyW8fI5Q58JEow+f8NltMMu3c6jTQt77KfkgThEsfB4TuJ0bhK9IeW1cenJbbAydUt8ReEIz7c8iAo'
        .'0aMjDBXCKt+zXBfAKUyIP5Z7V/u30ytIWqvH02LeQqm/a+06fKQlSpA87VQONgKDx8Md7USzloG4ItlI6fepehbBSnUF0f1E'
        .'HOlZxFGOtCboU+yL8Q02OaqjbphSIkTH9VxS3ZSoaUq05PDQBIZAi1z6/yzxED8hPzOxvlxPmwEID1JkR8DbPsQaaFhXGXB+'
        .'RbmAtke5yxguKSof9OrpabIpDlIOt1uhnyjbtuQjZWildRVQ5yJH4G/TwrzxcG3RomvUHXqgk46rC8qUAA5h1nrF5zdPgJRx'
        .'M2dttBZHod6GW+jWW85fJ62kU6bTJh3heUA0QwD3w3ECCRMhIiaUmZ+iqNXm+xcaHiAlMDhHTG9zjpGWsMfc6OwfJS0uMD9B'
        .'R2Nwm6ChprHE3uf1+SJDW19mcYeqr8zT2OkAAAAAAAAAAAAAAAAAAA4hNUI=';

    /** The answer for this process: measured once, on first use. */
    public static function available(): bool
    {
        /** @var bool|null $available */
        static $available = null;
        if ($available === null) {
            $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(self::PUBLIC_KEY, 64, "\n")."-----END PUBLIC KEY-----\n";
            $key = OpenSsl::quiet(static fn () => openssl_pkey_get_public($pem));
            $available = $key !== false && self::probe(static fn (string $signature): int|false => OpenSsl::quiet(
                static fn (): int|false => openssl_verify(self::MESSAGE, $signature, $key, 0),
            ));
        }

        return $available;
    }

    /**
     * Available only if $verify answers exactly 1 for the good signature and exactly 0 for the same
     * signature with its first bit flipped.
     *
     * @param  callable(string): (int|false)  $verify
     */
    public static function probe(callable $verify): bool
    {
        $good = (string) base64_decode(self::SIGNATURE, true);
        $bad = $good;
        $bad[0] = chr(ord($bad[0]) ^ 0x01);
        try {
            return $verify($good) === 1 && $verify($bad) === 0;
        } catch (\Throwable) {
            return false;
        }
    }
}
